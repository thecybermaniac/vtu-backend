<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WalletService
{
    // ── Credit ────────────────────────────────────────────────────────────
    public static function credit(
        User $user,
        float $amount,
        string $description,
        string $category = 'general',
        ?Model $transactable = null,
        bool $notify = true,
    ): Transaction {
        $transaction = DB::transaction(function () use ($user, $amount, $description, $category, $transactable) {
            $locked = User::lockForUpdate()->find($user->id);

            $balanceBefore = (float) $locked->balance;
            $balanceAfter  = $balanceBefore + $amount;

            $locked->update(['balance' => $balanceAfter]);

            return Transaction::create([
                'user_id'            => $locked->id,
                'type'               => 'credit',
                'category'           => $category,
                'amount'             => $amount,
                'balance_before'     => $balanceBefore,
                'balance_after'      => $balanceAfter,
                'description'        => $description,
                'reference'          => 'TXN-' . strtoupper(Str::random(12)),
                'status'             => 'success',
                'transactable_type'  => $transactable ? get_class($transactable) : null,
                'transactable_id'    => $transactable?->id,
            ]);
        });

        // Fires AFTER the DB transaction commits — never inside it, since a
        // push timeout would hold the row lock open and block other balance
        // operations on the same user.
        if ($notify) {
            $formattedAmount = '₦' . number_format($amount, 2);

            app(NotificationService::class)->send(
                $user,
                'Wallet Funded 💰',
                "{$formattedAmount} has been added to your uTill wallet. {$description}",
                'transaction',
                [
                    'type'           => 'credit',
                    'amount'         => $amount,
                    'balance_after'  => $transaction->balance_after,
                    'transaction_id' => $transaction->id,
                ]
            );
        }

        return $transaction;
    }

    // ── Debit ─────────────────────────────────────────────────────────────
    public static function debit(
        User $user,
        float $amount,
        string $description,
        string $category = 'general',
        ?Model $transactable = null,
        ?string $serviceName = null,
        bool $notify = true,
    ): Transaction {
        $transaction = DB::transaction(function () use ($user, $amount, $description, $category, $transactable) {
            $locked = User::lockForUpdate()->find($user->id);

            if ((float) $locked->balance < $amount) {
                throw new \Exception('Insufficient balance');
            }

            $balanceBefore = (float) $locked->balance;
            $balanceAfter  = $balanceBefore - $amount;

            $locked->update(['balance' => $balanceAfter]);

            return Transaction::create([
                'user_id'            => $locked->id,
                'type'               => 'debit',
                'category'           => $category,
                'amount'             => $amount,
                'balance_before'     => $balanceBefore,
                'balance_after'      => $balanceAfter,
                'description'        => $description,
                'reference'          => 'TXN-' . strtoupper(Str::random(12)),
                'status'             => 'success',
                'transactable_type'  => $transactable ? get_class($transactable) : null,
                'transactable_id'    => $transactable?->id,
            ]);
        });

        if ($notify) {
            $formattedAmount = '₦' . number_format($amount, 2);
            $title = $serviceName ? "{$serviceName} Purchase" : 'Wallet Debited';
            $body = $serviceName
                ? "{$formattedAmount} was deducted for {$serviceName}. {$description}"
                : "{$formattedAmount} has been deducted from your uTill wallet. {$description}";

            app(NotificationService::class)->send(
                $user,
                $title,
                $body,
                'transaction',
                [
                    'type'           => 'debit',
                    'amount'         => $amount,
                    'balance_after'  => $transaction->balance_after,
                    'transaction_id' => $transaction->id,
                    'service'        => $serviceName,
                ]
            );
        }

        return $transaction;
    }
}