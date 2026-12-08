<?php

namespace App\Http\Controllers;

use App\Models\Deposit;
use App\Models\User;
use App\Models\UserCard;
use App\Services\DepositService;
use App\Services\PaystackService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Wallet funding. The client can ask to START a payment and ask whether it
 * has been confirmed. It can never tell the server an amount to credit: money
 * reaches the wallet only through DepositService, from Paystack's own data.
 */
class PaystackController extends Controller
{
    public function __construct(
        private PaystackService $paystack,
        private DepositService $deposits,
    ) {}

    /**
     * POST /api/paystack/initialize
     */
    public function initialize(Request $request): JsonResponse
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'mode'   => ['nullable', 'in:deposit,card_link'],
            'amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
        ]);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        $isCardLink = $request->input('mode') === 'card_link';

        if ($isCardLink) {
            // Fixed by the server; whatever the client sent is ignored.
            $amountKobo = (int) config('wallet.card_link_amount_kobo');
        } else {
            if (! $request->filled('amount')) {
                return $this->fail('Enter an amount to fund your wallet.', 422);
            }

            $amountKobo = Money::toKobo($request->input('amount'));

            if ($error = $this->amountError($amountKobo)) {
                return $this->fail($error, 422);
            }
        }

        if (empty($user->email)) {
            return $this->fail('Add an email address to your profile before funding your wallet.', 422);
        }

        $deposit = $this->deposits->start(
            $user,
            $amountKobo,
            $isCardLink ? Deposit::PURPOSE_CARD_LINK : Deposit::PURPOSE_FUNDING,
        );

        try {
            $data = $this->paystack->initialize(
                $user->email,
                $amountKobo,
                $deposit->reference,
                ['userId' => $user->id, 'depositId' => $deposit->id, 'mode' => $isCardLink ? 'card_link' : 'deposit'],
                $isCardLink ? ['card'] : null,
            );
        } catch (\Throwable $e) {
            Log::error("[paystack:initialize] deposit {$deposit->id}: " . $e->getMessage());

            $deposit->status = Deposit::STATUS_FAILED;
            $deposit->gateway_response = 'Could not start payment';
            $deposit->save();

            return $this->fail('Could not start the payment. Please try again.', 502);
        }

        return response()->json([
            'success'           => true,
            'authorization_url' => $data['authorization_url'],
            'reference'         => $deposit->reference,
            'amount'            => $deposit->amount,
        ]);
    }

    /**
     * POST /api/paystack/verify
     *
     * Asks Paystack about the caller's own deposit and settles it server-side.
     * Safe to call repeatedly; it never credits twice.
     */
    public function verify(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reference' => ['required', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 400);
        }

        $user = $request->user();

        $deposit = Deposit::query()
            ->where('user_id', $user->id)
            ->where('reference', $request->input('reference'))
            ->first();

        if (! $deposit) {
            return $this->fail('Transaction not found.', 404);
        }

        if ($deposit->status === Deposit::STATUS_PENDING) {
            try {
                $deposit = $this->deposits->settle($deposit, $this->paystack->verify($deposit->reference));
            } catch (\Throwable $e) {
                Log::warning("[paystack:verify] deposit {$deposit->id}: " . $e->getMessage());
            }
        }

        return $this->depositResponse($deposit->fresh(), $user);
    }

    /**
     * POST /api/paystack/charge
     * Charges one of the caller's OWN saved cards. No WebView needed.
     */
    public function chargeCard(Request $request): JsonResponse
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'authorization_code' => ['required', 'string'],
            'amount'             => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 400);
        }

        // The card must belong to the caller; an arbitrary code is never charged.
        /** @var UserCard|null $card */
        $card = $user->cards()
            ->where('authorization_code', $request->input('authorization_code'))
            ->first();

        if (! $card) {
            return $this->fail('Card not found.', 404);
        }

        $amountKobo = Money::toKobo($request->input('amount'));

        if ($error = $this->amountError($amountKobo)) {
            return $this->fail($error, 422);
        }

        if (empty($user->email)) {
            return $this->fail('Add an email address to your profile before funding your wallet.', 422);
        }

        $deposit = $this->deposits->start($user, $amountKobo);

        try {
            $tx = $this->paystack->chargeAuthorization(
                $card->authorization_code,
                $user->email,
                $amountKobo,
                $deposit->reference,
            );
        } catch (\Throwable $e) {
            // The outcome is unknown (the charge may have gone through), so the
            // deposit stays pending; the webhook or verify will settle it.
            Log::error("[paystack:charge] deposit {$deposit->id}: " . $e->getMessage());

            return $this->fail('We could not confirm the charge. If your card was debited, your wallet will be credited automatically.', 502);
        }

        // Card needs a 2FA/OTP challenge: hand back the URL; the deposit stays
        // pending until the webhook or verify settles it.
        if (! empty($tx['paused'])) {
            return response()->json([
                'success'           => false,
                'requires_action'   => true,
                'authorization_url' => $tx['authorization_url'] ?? null,
                'reference'         => $deposit->reference,
                'message'           => 'Card requires additional verification',
            ]);
        }

        $deposit = $this->deposits->settle($deposit, $tx);

        return $this->depositResponse($deposit, $user);
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private function amountError(int $amountKobo): ?string
    {
        $min = (int) config('wallet.min_funding_kobo');
        $max = (int) config('wallet.max_funding_kobo');

        if ($amountKobo < $min || $amountKobo > $max) {
            return 'Amount must be between ' . Money::format($min) . ' and ' . Money::format($max) . '.';
        }

        return null;
    }

    private function depositResponse(Deposit $deposit, User $user): JsonResponse
    {
        if ($deposit->status === Deposit::STATUS_SUCCESS) {
            return response()->json([
                'success'        => true,
                'status'         => $deposit->status,
                'transaction'    => [
                    'reference' => $deposit->reference,
                    'amount'    => (float) $deposit->amount,
                    'status'    => 'success',
                    'paidAt'    => $deposit->paid_at?->toIso8601String(),
                    'channel'   => $deposit->channel,
                    'currency'  => $deposit->currency,
                ],
                'balance'        => $user->fresh()->balance,
                'card'           => $deposit->user_card_id ? UserCard::find($deposit->user_card_id) : null,
            ]);
        }

        if ($deposit->status === Deposit::STATUS_FAILED) {
            return response()->json([
                'success' => false,
                'status'  => $deposit->status,
                'message' => $deposit->gateway_response ?: 'Payment failed.',
            ], 402);
        }

        return response()->json([
            'success' => false,
            'status'  => Deposit::STATUS_PENDING,
            'message' => 'Your payment is still being confirmed.',
        ], 202);
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
