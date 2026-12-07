<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientBalanceException;
use App\Models\Transaction;
use App\Services\VtuNgService;
use App\Services\WalletService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ServicesController extends Controller
{
    protected const VALID_NETWORKS = ['mtn', 'glo', 'airtel', '9mobile'];

    protected const VALID_BETTING_PLATFORMS = [
        '1xBet',
        'BangBet',
        'Bet9ja',
        'BetKing',
        'BetLand',
        'BetLion',
        'BetWay',
        'CloudBet',
        'LiveScoreBet',
        'MerryBet',
        'NaijaBet',
        'NairaBet',
        'SupaBet',
    ];

    protected const VALID_ELECTRICITY_PROVIDERS = [
        'ikeja-electric',
        'eko-electric',
        'kano-electric',
        'portharcourt-electric',
        'jos-electric',
        'ibadan-electric',
        'kaduna-electric',
        'abuja-electric',
        'enugu-electric',
        'benin-electric',
        'aba-electric',
        'yola-electric',
    ];

    protected const VALID_ELECTRICITY_VARIATIONS = ['prepaid', 'postpaid'];

    protected const VALID_TV_PLATFORMS = ['dstv', 'gotv', 'startimes'];

    public function __construct(protected VtuNgService $vtu) {}

    /**
     * POST /services/airtime
     */
    public function airtime(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string',
            'amount' => 'required|numeric|min:50|decimal:0,2',
            'network_id' => ['required', 'string', Rule::in(self::VALID_NETWORKS)],
        ], [
            'network_id.in' => 'network_id must be one of: ' . implode(', ', self::VALID_NETWORKS),
            'amount.min' => 'Amount must be a number and at least ₦50',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 400);
        }

        $user = $request->user();
        $phone = $request->input('phone');
        $amount = (float) $request->input('amount');
        $amountKobo = Money::toKobo($request->input('amount'));
        $networkId = strtolower($request->input('network_id'));
        $serviceName = strtoupper($networkId) . ' Airtime';

        // ── Debit wallet upfront ─────────────────────────────────────
        try {
            $walletTransaction = WalletService::debit(
                $user,
                $amountKobo,
                "Airtime purchase - {$phone}",
                'airtime',
                null,
                $serviceName,
            );
        } catch (InsufficientBalanceException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 402);
        }

        try {
            $jwt = $this->vtu->getJwt();
        } catch (\Throwable $e) {
            Log::error('[airtime] JWT error: ' . $e->getMessage());
            $this->refund($walletTransaction, 'Refund - could not authenticate with airtime service');
            return response()->json([
                'success' => false,
                'message' => 'Could not authenticate with airtime service',
            ], 502);
        }

        try {
            $vtuResponse = $this->vtu->purchaseAirtime($jwt, $phone, $networkId, $amount);
        } catch (\Throwable $e) {
            Log::error('[airtime] vtu.ng request failed: ' . $e->getMessage());
            $this->refund($walletTransaction, 'Refund - failed to reach airtime service');
            return response()->json([
                'success' => false,
                'message' => 'Failed to reach airtime service. Try again.',
            ], 502);
        }

        Log::info('[airtime] vtu.ng response: ' . json_encode($vtuResponse));

        if (($vtuResponse['code'] ?? null) !== 'success') {
            $this->refund($walletTransaction, 'Refund - airtime purchase failed');
            return response()->json([
                'success' => false,
                'message' => $vtuResponse['message'] ?? 'Airtime purchase failed',
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $vtuResponse['message'] ?? null,
            'data' => [
                'network' => $vtuResponse['data']['network'] ?? null,
                'phone' => $vtuResponse['data']['phone'] ?? null,
                'amount' => $vtuResponse['data']['amount'] ?? null,
                'order_id' => $vtuResponse['data']['order_id'] ?? null,
                'transaction_id' => $walletTransaction->id,
                'balance' => $walletTransaction->balance_after,
            ],
        ]);
    }

    /**
     * POST /services/data
     *
     * NOTE: the original Expo route had no `amount` field — added as
     * required here since WalletService needs a concrete figure to debit.
     */
    public function data(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string',
            'variation_id' => 'required',
            'amount' => 'required|numeric|min:1|decimal:0,2',
            'network_id' => ['required', 'string', Rule::in(self::VALID_NETWORKS)],
            'plan_name' => 'nullable|string',
        ], [
            'network_id.in' => 'network_id must be one of: ' . implode(', ', self::VALID_NETWORKS),
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 400);
        }

        $user = $request->user();
        $phone = $request->input('phone');
        $variationId = (int) $request->input('variation_id');
        $amount = (float) $request->input('amount');
        $amountKobo = Money::toKobo($request->input('amount'));
        $planName = $request->input('plan_name');
        $networkId = strtolower($request->input('network_id'));
        $serviceName = strtoupper($networkId) . ' Data' . ($planName ? " ({$planName})" : '');

        try {
            $walletTransaction = WalletService::debit(
                $user,
                $amountKobo,
                "Data purchase - {$phone}" . ($planName ? " ({$planName})" : ''),
                'data',
                null,
                $serviceName,
            );
        } catch (InsufficientBalanceException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 402);
        }

        try {
            $jwt = $this->vtu->getJwt();
        } catch (\Throwable $e) {
            Log::error('[data] JWT error: ' . $e->getMessage());
            $this->refund($walletTransaction, 'Refund - could not authenticate with data service');
            return response()->json([
                'success' => false,
                'message' => 'Could not authenticate with data service',
            ], 502);
        }

        Log::info("[data] Initiating purchase: {$phone} | {$networkId} | variation={$variationId}" . ($planName ? " | plan=\"{$planName}\"" : ''));

        try {
            $vtuResponse = $this->vtu->purchaseData($jwt, $phone, $networkId, $variationId);
        } catch (\Throwable $e) {
            Log::error('[data] vtu.ng request failed: ' . $e->getMessage());
            $this->refund($walletTransaction, 'Refund - failed to reach data service');
            return response()->json([
                'success' => false,
                'message' => 'Failed to reach data service. Try again.',
            ], 502);
        }

        Log::info('[data] vtu.ng response: ' . json_encode($vtuResponse));

        if (($vtuResponse['code'] ?? null) !== 'success') {
            $this->refund($walletTransaction, 'Refund - data purchase failed');
            return response()->json([
                'success' => false,
                'message' => $vtuResponse['message'] ?? 'Data purchase failed',
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $vtuResponse['message'] ?? null,
            'data' => [
                'network' => $vtuResponse['data']['network'] ?? null,
                'phone' => $vtuResponse['data']['phone'] ?? null,
                'plan' => $planName ?? ($vtuResponse['data']['plan'] ?? null),
                'variation_id' => $variationId,
                'order_id' => $vtuResponse['data']['order_id'] ?? null,
                'transaction_id' => $walletTransaction->id,
                'balance' => $walletTransaction->balance_after,
            ],
        ]);
    }

    /**
     * POST /services/betting
     */
    public function betting(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|string',
            'service_id' => ['required', 'string', Rule::in(self::VALID_BETTING_PLATFORMS)],
            'amount' => 'required|numeric|min:1|decimal:0,2',
        ], [
            'service_id.in' => 'service_id must be one of: ' . implode(', ', self::VALID_BETTING_PLATFORMS),
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 400);
        }

        $user = $request->user();
        $customerId = $request->input('customer_id');
        $serviceId = $request->input('service_id');
        $amount = (float) $request->input('amount');
        $amountKobo = Money::toKobo($request->input('amount'));

        try {
            $jwt = $this->vtu->getJwt();
        } catch (\Throwable $e) {
            Log::error('[betting] JWT error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Could not authenticate with data service',
            ], 502);
        }

        // Verify BEFORE debiting — no point taking funds for an account
        // ID vtu.ng can't even recognize.
        try {
            $verifyResponse = $this->vtu->verifyCustomer($jwt, $customerId, $serviceId);
        } catch (\Throwable $e) {
            Log::error('[betting] Verification error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => "Could not verify customer's account ID",
            ], 502);
        }

        Log::info('[betting] vtu.ng verify response: ' . json_encode($verifyResponse));

        try {
            $walletTransaction = WalletService::debit(
                $user,
                $amountKobo,
                "Betting funding - {$serviceId} ({$customerId})",
                'betting',
                null,
                $serviceId,
            );
        } catch (InsufficientBalanceException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 402);
        }

        Log::info("[betting] Initiating funding: {$customerId} | {$serviceId} | {$amount}");

        try {
            $vtuResponse = $this->vtu->fundBettingAccount($jwt, $customerId, $serviceId, $amount);
        } catch (\Throwable $e) {
            Log::error('[betting] vtu.ng request failed: ' . $e->getMessage());
            $this->refund($walletTransaction, 'Refund - failed to reach betting service');
            return response()->json([
                'success' => false,
                'message' => 'Failed to reach betting service. Try again.',
            ], 502);
        }

        Log::info('[betting] vtu.ng response: ' . json_encode($vtuResponse));

        if (($vtuResponse['code'] ?? null) !== 'success') {
            $this->refund($walletTransaction, "Refund - {$serviceId} funding failed");
            return response()->json([
                'success' => false,
                'message' => $vtuResponse['message'] ?? "{$serviceId} funding failed",
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $vtuResponse['message'] ?? null,
            'data' => [
                'platform' => $vtuResponse['data']['service_name'] ?? null,
                'customer_id' => $vtuResponse['data']['customer_id'] ?? null,
                'amount' => $vtuResponse['data']['amount_charged'] ?? null,
                'order_id' => $vtuResponse['data']['order_id'] ?? null,
                'transaction_id' => $walletTransaction->id,
                'balance' => $walletTransaction->balance_after,
            ],
        ]);
    }

    /**
     * POST /services/electricity
     */
    public function electricity(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|string',
            'service_id' => ['required', 'string', Rule::in(self::VALID_ELECTRICITY_PROVIDERS)],
            'variation_id' => ['required', 'string', Rule::in(self::VALID_ELECTRICITY_VARIATIONS)],
            'amount' => 'required|numeric|min:1|max:100000|decimal:0,2',
        ], [
            'service_id.in' => 'service_id must be one of: ' . implode(', ', self::VALID_ELECTRICITY_PROVIDERS),
            'variation_id.in' => 'variation_id must be either: prepaid or postpaid',
            'amount.min' => 'amount must be between ₦1 and ₦100,000',
            'amount.max' => 'amount must be between ₦1 and ₦100,000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 400);
        }

        $user = $request->user();
        $customerId = $request->input('customer_id');
        $serviceId = $request->input('service_id');
        $variationId = $request->input('variation_id');
        $amount = (float) $request->input('amount');
        $amountKobo = Money::toKobo($request->input('amount'));

        try {
            $jwt = $this->vtu->getJwt();
        } catch (\Throwable $e) {
            Log::error('[electricity] JWT error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Could not authenticate with electricity service',
            ], 502);
        }

        try {
            $verifyResponse = $this->vtu->verifyCustomer($jwt, $customerId, $serviceId, $variationId);
        } catch (\Throwable $e) {
            Log::error('[electricity] Verification error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Could not verify meter/account number',
            ], 502);
        }

        Log::info('[electricity] vtu.ng verify response: ' . json_encode($verifyResponse));

        $verifySuccess = ($verifyResponse['success'] ?? false) === true
            || ($verifyResponse['code'] ?? null) === 'success';

        if (!$verifySuccess) {
            return response()->json([
                'success' => false,
                'message' => $verifyResponse['message'] ?? 'Meter/account verification failed',
            ], 400);
        }

        $serviceName = ucwords(str_replace('-', ' ', $serviceId));

        try {
            $walletTransaction = WalletService::debit(
                $user,
                $amountKobo,
                "Electricity purchase - {$serviceId} ({$customerId})",
                'electricity',
                null,
                $serviceName,
            );
        } catch (InsufficientBalanceException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 402);
        }

        Log::info("[electricity] Initiating purchase: {$customerId} | {$serviceId} | {$variationId} | ₦{$amount}");

        try {
            $vtuResponse = $this->vtu->purchaseElectricity($jwt, $customerId, $serviceId, $variationId, $amount);
        } catch (\Throwable $e) {
            Log::error('[electricity] vtu.ng request failed: ' . $e->getMessage());
            $this->refund($walletTransaction, 'Refund - failed to reach electricity service');
            return response()->json([
                'success' => false,
                'message' => 'Failed to reach electricity service. Try again.',
            ], 502);
        }

        Log::info('[electricity] vtu.ng response: ' . json_encode($vtuResponse));

        if (($vtuResponse['code'] ?? null) !== 'success') {
            $this->refund($walletTransaction, 'Refund - electricity purchase failed');
            return response()->json([
                'success' => false,
                'message' => $vtuResponse['message'] ?? 'Electricity purchase failed',
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $vtuResponse['message'] ?? null,
            'data' => [
                'token' => $vtuResponse['data']['token'] ?? null,
                'units' => $vtuResponse['data']['units'] ?? null,
                'provider' => $vtuResponse['data']['service_name'] ?? null,
                'customer_id' => $vtuResponse['data']['customer_id'] ?? null,
                'customer_name' => $vtuResponse['data']['name'] ?? ($vtuResponse['data']['customer_name'] ?? null),
                'amount' => $vtuResponse['data']['amount_charged'] ?? null,
                'order_id' => $vtuResponse['data']['order_id'] ?? null,
                'transaction_id' => $walletTransaction->id,
                'balance' => $walletTransaction->balance_after,
            ],
        ]);
    }

    /**
     * POST /services/tv
     */
    public function tv(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|string',
            'service_id' => ['required', 'string', Rule::in(self::VALID_TV_PLATFORMS)],
            'amount' => 'required|numeric|min:1|decimal:0,2',
            'subscription_type' => 'nullable|string',
            'variation_id' => 'nullable|string',
        ], [
            'service_id.in' => 'service_id must be one of: ' . implode(', ', self::VALID_TV_PLATFORMS),
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 400);
        }

        $user = $request->user();
        $customerId = $request->input('customer_id');
        $serviceId = $request->input('service_id');
        $amount = (float) $request->input('amount');
        $amountKobo = Money::toKobo($request->input('amount'));
        $subscriptionType = $request->input('subscription_type');
        $variationId = $request->input('variation_id');

        try {
            $jwt = $this->vtu->getJwt();
        } catch (\Throwable $e) {
            Log::error('[tv] JWT error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Could not authenticate with tv service',
            ], 502);
        }

        try {
            $verifyResponse = $this->vtu->verifyCustomer($jwt, $customerId, $serviceId);
        } catch (\Throwable $e) {
            Log::error('[tv] Verification error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => "Could not verify customer's account ID",
            ], 502);
        }

        Log::info('[tv] vtu.ng verify response: ' . json_encode($verifyResponse));

        $serviceName = strtoupper($serviceId);

        try {
            $walletTransaction = WalletService::debit(
                $user,
                $amountKobo,
                "TV subscription - {$serviceId} ({$customerId})",
                'tv',
                null,
                $serviceName,
            );
        } catch (InsufficientBalanceException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 402);
        }

        Log::info("[tv] Initiating subscription: {$customerId} | {$serviceId} | {$amount}");

        try {
            $vtuResponse = $this->vtu->purchaseTvSubscription($jwt, $customerId, $serviceId, $variationId, $subscriptionType, $amount);
        } catch (\Throwable $e) {
            Log::error('[tv] vtu.ng request failed: ' . $e->getMessage());
            $this->refund($walletTransaction, 'Refund - failed to reach TV subscription service');
            return response()->json([
                'success' => false,
                'message' => 'Failed to reach betting service. Try again.',
            ], 502);
        }

        Log::info('[tv] vtu.ng response: ' . json_encode($vtuResponse));

        if (($vtuResponse['code'] ?? null) !== 'success') {
            $this->refund($walletTransaction, "Refund - {$serviceId} subscription failed");
            return response()->json([
                'success' => false,
                'message' => $vtuResponse['message'] ?? "{$serviceId} subscription failed",
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $vtuResponse['message'] ?? null,
            'data' => [
                'platform' => $vtuResponse['data']['service_name'] ?? null,
                'customer_id' => $vtuResponse['data']['customer_id'] ?? null,
                'amount' => $vtuResponse['data']['amount_charged'] ?? null,
                'order_id' => $vtuResponse['data']['order_id'] ?? null,
                'transaction_id' => $walletTransaction->id,
                'balance' => $walletTransaction->balance_after,
            ],
        ]);
    }

    /**
     * POST /services/verify-customer
     */
    public function verifyCustomer(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|string',
            'service_id' => 'required|string',
            'variation_id' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'customer_id and service_id are required',
            ], 400);
        }

        $customerId = $request->input('customer_id');
        $serviceId = $request->input('service_id');
        $variationId = $request->input('variation_id');

        try {
            $jwt = $this->vtu->getJwt();
        } catch (\Throwable $e) {
            Log::error('[verify-customer] JWT error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Could not authenticate with VTU service',
            ], 502);
        }

        Log::info('[verify-customer] vtu.ng request: ' . json_encode([
            'customer_id' => $customerId,
            'service_id' => $serviceId,
            'variation_id' => $variationId,
        ]));

        try {
            $data = $this->vtu->verifyCustomer($jwt, $customerId, $serviceId, $variationId);
        } catch (\Throwable $e) {
            Log::error('[verify-customer] request failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Could not verify customer account',
            ], 400);
        }

        Log::info('[verify-customer] vtu.ng response: ' . json_encode($data));

        if (($data['code'] ?? null) !== 'success') {
            return response()->json([
                'success' => false,
                'message' => $data['message'] ?? 'Could not verify customer account',
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $data['message'] ?? null,
            'data' => $data['data'] ?? null,
        ]);
    }

    /**
     * Refund a failed purchase back to the user's wallet after a debit
     * already succeeded. Suppresses the standard "Wallet Debited"-style
     * notify since a refund isn't a fresh credit the user requested —
     * still notifies, but the message is refund-specific via $description.
     */
    protected function refund(Transaction $original, string $description): void
    {
        try {
            WalletService::reverse($original, $description);
        } catch (\Throwable $e) {
            // A refund failing is serious — the user was charged with
            // nothing to show for it. Log loudly so it can be manually reconciled.
            Log::critical("[refund] FAILED to reverse transaction {$original->id} for user {$original->user_id}: " . $e->getMessage());
        }
    }
}
