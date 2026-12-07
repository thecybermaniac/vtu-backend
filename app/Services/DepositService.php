<?php

namespace App\Services;

use App\Models\Deposit;
use App\Models\User;
use App\Models\UserCard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The single place a Paystack payment becomes wallet money.
 *
 * settle() is safe to call any number of times, from the webhook, the verify
 * endpoint, or a saved-card charge, in any order or at the same time: the
 * deposit row is locked, the amount and currency are checked against what we
 * asked Paystack to charge, and the credit carries an idempotency key.
 */
class DepositService
{
    public function start(User $user, int $amountKobo, string $purpose = Deposit::PURPOSE_FUNDING): Deposit
    {
        return Deposit::create([
            'user_id'     => $user->id,
            'reference'   => 'dep_' . strtolower((string) Str::ulid()),
            'purpose'     => $purpose,
            'amount_kobo' => $amountKobo,
            'currency'    => 'NGN',
            'status'      => Deposit::STATUS_PENDING,
        ]);
    }

    /**
     * @param array $tx Paystack's transaction `data` object
     */
    public function settle(Deposit $deposit, array $tx): Deposit
    {
        return DB::transaction(function () use ($deposit, $tx) {
            $locked = Deposit::query()->lockForUpdate()->findOrFail($deposit->id);

            if ($locked->status === Deposit::STATUS_SUCCESS) {
                return $locked; // already credited
            }

            $status = $tx['status'] ?? null;

            if ($status !== 'success') {
                if (in_array($status, ['failed', 'abandoned', 'reversed'], true)) {
                    $locked->status = Deposit::STATUS_FAILED;
                    $locked->gateway_response = $tx['gateway_response'] ?? $status;
                    $locked->save();
                }

                return $locked; // otherwise still in progress: leave pending
            }

            // The amount we credit is the amount WE asked for. If Paystack says
            // a different amount or currency was paid, nothing is credited.
            if ((int) ($tx['amount'] ?? 0) !== (int) $locked->amount_kobo
                || strtoupper((string) ($tx['currency'] ?? '')) !== $locked->currency) {
                $locked->status = Deposit::STATUS_FAILED;
                $locked->gateway_response = 'Amount or currency mismatch';
                $locked->save();

                Log::critical("[deposit] amount/currency mismatch, NOT credited: deposit {$locked->id} ({$locked->reference}) expected {$locked->amount_kobo} {$locked->currency}, got " . ($tx['amount'] ?? 'null') . ' ' . ($tx['currency'] ?? 'null'));

                return $locked;
            }

            $user = User::query()->findOrFail($locked->user_id);
            $isCardLink = $locked->purpose === Deposit::PURPOSE_CARD_LINK;

            WalletService::credit(
                user: $user,
                amountKobo: (int) $locked->amount_kobo,
                description: $isCardLink ? 'Card verification charge credited back' : 'Wallet funding via Paystack',
                category: $isCardLink ? 'card_link' : 'wallet_funding',
                transactable: $locked,
                idempotencyKey: "deposit:{$locked->id}",
            );

            $locked->status = Deposit::STATUS_SUCCESS;
            $locked->channel = $tx['channel'] ?? null;
            $locked->gateway_response = $tx['gateway_response'] ?? null;
            $locked->paid_at = isset($tx['paid_at']) ? \Illuminate\Support\Carbon::parse($tx['paid_at']) : now();
            $locked->credited_at = now();
            $locked->save();

            if ($isCardLink) {
                $card = $this->saveCard($user, $tx['authorization'] ?? null);
                $locked->user_card_id = $card?->id;
                $locked->save();
            }

            return $locked;
        });
    }

    /** Saved only from Paystack's own data, never from what a client sends. */
    private function saveCard(User $user, ?array $auth): ?UserCard
    {
        if (! $auth || empty($auth['authorization_code']) || empty($auth['reusable'])) {
            return null;
        }

        return $user->cards()->updateOrCreate(
            ['authorization_code' => $auth['authorization_code']],
            [
                'bank'       => $auth['bank'] ?? null,
                'card_type'  => $auth['card_type'] ?? null,
                'brand'      => $auth['brand'] ?? null,
                'last4'      => (string) ($auth['last4'] ?? ''),
                'exp_month'  => (string) ($auth['exp_month'] ?? ''),
                'exp_year'   => (string) ($auth['exp_year'] ?? ''),
                'signature'  => $auth['signature'] ?? null,
                'reusable'   => true,
                'is_default' => ! $user->cards()->exists(),
            ]
        );
    }
}
