<?php

namespace App\Services;

use App\Exceptions\InsufficientBalanceException;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The only code allowed to change a user's balance.
 *
 * Every amount is integer kobo. Every movement runs inside a DB transaction
 * that row-locks the user, writes the new balance, and appends a ledger row
 * (balance_before/after) so balances can always be reconciled from
 * the transactions table.
 */
class WalletService
{
    // ── Credit ────────────────────────────────────────────────────────────
    public static function credit(
        User $user,
        int $amountKobo,
        string $description,
        string $category = 'general',
        ?Model $transactable = null,
        bool $notify = true,
        ?string $idempotencyKey = null,
    ): Transaction {
        return self::apply(
            $user,
            Transaction::TYPE_CREDIT,
            $amountKobo,
            $description,
            $category,
            $transactable,
            $notify,
            $idempotencyKey,
        );
    }

    // ── Debit ─────────────────────────────────────────────────────────────

    /**
     * @throws InsufficientBalanceException when the balance cannot cover the amount
     */
    public static function debit(
        User $user,
        int $amountKobo,
        string $description,
        string $category = 'general',
        ?Model $transactable = null,
        ?string $serviceName = null,
        bool $notify = true,
        ?string $idempotencyKey = null,
    ): Transaction {
        return self::apply(
            $user,
            Transaction::TYPE_DEBIT,
            $amountKobo,
            $description,
            $category,
            $transactable,
            $notify,
            $idempotencyKey,
            $serviceName,
        );
    }

    // ── Reverse (refund) ──────────────────────────────────────────────────

    /**
     * Refund a debit. Safe to call more than once: a debit is reversed at
     * most once, and repeat calls return the original refund transaction.
     */
    public static function reverse(Transaction $original, string $description, bool $notify = true): Transaction
    {
        if ($original->type !== Transaction::TYPE_DEBIT) {
            throw new InvalidArgumentException('Only debit transactions can be reversed.');
        }

        return DB::transaction(function () use ($original, $description, $notify) {
            $user = User::query()->lockForUpdate()->findOrFail($original->user_id);
            $debit = Transaction::query()->lockForUpdate()->findOrFail($original->id);

            $existing = Transaction::query()
                ->where('reverses_transaction_id', $debit->id)
                ->first();

            if ($existing) {
                return $existing;
            }

            $refund = self::apply(
                $user,
                Transaction::TYPE_CREDIT,
                (int) $debit->amount_kobo,
                $description,
                $debit->category . '_refund',
                null,
                $notify,
                null,
                null,
                $debit->id,
            );

            $debit->status = Transaction::STATUS_REVERSED;
            $debit->save();

            return $refund;
        });
    }

    // ── Internals ─────────────────────────────────────────────────────────
    private static function apply(
        User $user,
        string $type,
        int $amountKobo,
        string $description,
        string $category,
        ?Model $transactable,
        bool $notify,
        ?string $idempotencyKey,
        ?string $serviceName = null,
        ?int $reversesTransactionId = null,
    ): Transaction {
        if ($amountKobo <= 0) {
            throw new InvalidArgumentException('Amount must be greater than zero.');
        }

        $transaction = DB::transaction(function () use (
            $user, $type, $amountKobo, $description, $category, $transactable,
            $idempotencyKey, $reversesTransactionId,
        ) {
            // The row lock serialises every wallet operation for this user.
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($idempotencyKey !== null) {
                $existing = Transaction::query()
                    ->where('user_id', $locked->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    if ($existing->type !== $type || (int) $existing->amount_kobo !== $amountKobo) {
                        throw new InvalidArgumentException('Idempotency key was already used for a different request.');
                    }

                    return $existing; // replay: wasRecentlyCreated stays false
                }
            }

            $before = (int) $locked->balance_kobo;
            $after  = $type === Transaction::TYPE_CREDIT
                ? $before + $amountKobo
                : $before - $amountKobo;

            if ($after < 0) {
                throw new InsufficientBalanceException();
            }

            // Direct assignment on purpose. balance_kobo is deliberately not
            // mass-assignable, so ->update(['balance_kobo' => …]) would be
            // silently discarded (which is how the original bug happened).
            $locked->balance_kobo = $after;
            $locked->save();

            return Transaction::create([
                'user_id'                 => $locked->id,
                'type'                    => $type,
                'category'                => $category,
                'amount_kobo'             => $amountKobo,
                'balance_before_kobo'     => $before,
                'balance_after_kobo'      => $after,
                'description'             => $description,
                'reference'               => 'TXN-' . strtoupper(Str::random(12)),
                'idempotency_key'         => $idempotencyKey,
                'reverses_transaction_id' => $reversesTransactionId,
                'status'                  => Transaction::STATUS_SUCCESS,
                'transactable_type'       => $transactable ? get_class($transactable) : null,
                'transactable_id'         => $transactable?->id,
            ]);
        });

        // Keep the caller's in-memory model in step with the database.
        $user->balance_kobo = $transaction->balance_after_kobo;
        $user->syncOriginalAttribute('balance_kobo');

        if ($notify && $transaction->wasRecentlyCreated) {
            // Runs after the outermost DB transaction commits (immediately if
            // none is open): a slow push call must never hold the row lock.
            DB::afterCommit(fn () => self::notify($user, $transaction, $type, $category, $description, $serviceName));
        }

        return $transaction;
    }

    private static function notify(
        User $user,
        Transaction $transaction,
        string $type,
        string $category,
        string $description,
        ?string $serviceName,
    ): void {
        $amount = Money::format((int) $transaction->amount_kobo);
        $isRefund = str_ends_with($category, '_refund');

        if ($type === Transaction::TYPE_CREDIT) {
            $title = $isRefund ? 'Refund Processed' : 'Wallet Funded 💰';
            $body  = $isRefund
                ? "{$amount} has been refunded to your uTill wallet. {$description}"
                : "{$amount} has been added to your uTill wallet. {$description}";
        } else {
            $title = $serviceName ? "{$serviceName} Purchase" : 'Wallet Debited';
            $body  = $serviceName
                ? "{$amount} was deducted for {$serviceName}. {$description}"
                : "{$amount} has been deducted from your uTill wallet. {$description}";
        }

        app(NotificationService::class)->send(
            $user,
            $title,
            $body,
            'transaction',
            [
                'type'           => $type,
                'amount'         => (float) Money::toNaira((int) $transaction->amount_kobo),
                'balance_after'  => (float) Money::toNaira((int) $transaction->balance_after_kobo),
                'transaction_id' => $transaction->id,
                'service'        => $serviceName,
            ]
        );
    }
}
