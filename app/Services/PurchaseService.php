<?php

namespace App\Services;

use App\Contracts\VendorGateway;
use App\Exceptions\DailyLimitExceededException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\ServiceUnavailableException;
use App\Models\Purchase;
use App\Models\Transaction;
use App\Models\User;
use App\Support\VendorOutcome;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Runs a purchase end to end:
 *
 *   created → debited → success
 *                     → failed   (vendor said no: wallet refunded)
 *                     → pending  (vendor outcome unknown: requeried, never refunded blindly)
 *                     → needs_review (unresolved for too long: a human decides)
 *
 * The wallet debit and the "submitted" marker commit together BEFORE the
 * vendor is called, so a crash can never leave money taken with no record.
 */
class PurchaseService
{
    public function __construct(private VendorGateway $gateway) {}

    /**
     * @param array{
     *   service:string, provider:string, customer_ref:string, amount_kobo:int,
     *   product_id?:?int, meta?:array, description:string, service_name:string
     * } $order
     * @return array{0:Purchase, 1:bool} [purchase, replayed]
     *
     * @throws ServiceUnavailableException
     * @throws DailyLimitExceededException
     * @throws IdempotencyConflictException
     */
    public function place(User $user, string $idempotencyKey, array $order): array
    {
        if (in_array($order['service'], config('vtu.disabled_services', []), true)) {
            throw new ServiceUnavailableException();
        }

        [$purchase, $replayed] = $this->createOrReplay($user, $idempotencyKey, $order);

        if ($replayed) {
            return [$purchase, true];
        }

        return [$this->execute($purchase), false];
    }

    // ── Create (or find the existing one for this idempotency key) ───────────
    private function createOrReplay(User $user, string $key, array $order): array
    {
        $fingerprint = hash('sha256', json_encode([
            $order['service'], $order['provider'], $order['customer_ref'],
            $order['amount_kobo'], $order['product_id'] ?? null, $order['meta']['subscription_type'] ?? null,
            $order['meta']['meter_type'] ?? null,
        ]));

        try {
            return DB::transaction(function () use ($user, $key, $order, $fingerprint) {
                // Serialises this user's purchases so the daily limit cannot be raced.
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);

                $existing = Purchase::query()->where('user_id', $locked->id)->where('idempotency_key', $key)->first();
                if ($existing) {
                    return [$this->guardReplay($existing, $fingerprint), true];
                }

                $this->assertWithinDailyLimit($locked, (int) $order['amount_kobo']);

                $purchase = Purchase::create([
                    'user_id'         => $locked->id,
                    'service'         => $order['service'],
                    'provider'        => $order['provider'],
                    'customer_ref'    => $order['customer_ref'],
                    'product_id'      => $order['product_id'] ?? null,
                    'amount_kobo'     => $order['amount_kobo'],
                    'status'          => Purchase::STATUS_CREATED,
                    'request_id'      => 'ez_' . strtolower((string) Str::ulid()),
                    'idempotency_key' => $key,
                    'fingerprint'     => $fingerprint,
                    'meta'            => array_merge($order['meta'] ?? [], [
                        'description'  => $order['description'],
                        'service_name' => $order['service_name'],
                    ]),
                ]);

                return [$purchase, false];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request with the same key won the insert.
            $existing = Purchase::query()->where('user_id', $user->id)->where('idempotency_key', $key)->firstOrFail();

            return [$this->guardReplay($existing, $fingerprint), true];
        }
    }

    private function guardReplay(Purchase $existing, string $fingerprint): Purchase
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw new IdempotencyConflictException();
        }

        return $existing;
    }

    private function assertWithinDailyLimit(User $user, int $amountKobo): void
    {
        $spent = (int) Purchase::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->startOfDay())
            // `created` counts too: those orders are in flight (their wallet debit
            // happens just after this lock is released), and ignoring them let
            // concurrent requests all see "nothing spent yet". Orders that never
            // got going are closed as `failed` by the reconciler within minutes.
            ->whereIn('status', [
                Purchase::STATUS_CREATED, Purchase::STATUS_DEBITED, Purchase::STATUS_PENDING,
                Purchase::STATUS_SUCCESS, Purchase::STATUS_NEEDS_REVIEW,
            ])
            ->sum('amount_kobo');

        if ($spent + $amountKobo > (int) config('vtu.daily_limit_kobo')) {
            throw new DailyLimitExceededException();
        }
    }

    // ── Charge, submit, settle ───────────────────────────────────────────
    private function execute(Purchase $p): Purchase
    {
        $user = User::findOrFail($p->user_id);

        try {
            // One transaction: the money leaves AND the order records that it
            // is being submitted. Either both happen or neither does.
            DB::transaction(function () use ($user, $p) {
                $debit = WalletService::debit(
                    $user,
                    (int) $p->amount_kobo,
                    $p->meta['description'] ?? ucfirst($p->service) . ' purchase',
                    $p->service,
                    $p,
                    $p->meta['service_name'] ?? null,
                    idempotencyKey: "purchase:{$p->id}",
                );

                $p->update([
                    'status'               => Purchase::STATUS_DEBITED,
                    'debit_transaction_id' => $debit->id,
                    'submitted_at'         => now(),
                ]);
            });
        } catch (InsufficientBalanceException $e) {
            $p->update([
                'status'         => Purchase::STATUS_FAILED,
                'failure_reason' => 'insufficient_balance',
                'settled_at'     => now(),
            ]);

            return $p;
        }

        try {
            $outcome = $this->gateway->purchase($p);
        } catch (\Throwable $e) {
            // The gateway should never throw, but if it does we do NOT know
            // whether the vendor got the request, so it must stay pending.
            Log::error("[purchase {$p->id}] gateway threw: " . $e->getMessage());
            $outcome = VendorOutcome::pending('We are confirming your order with the service provider.');
        }

        return $this->settle($p, $outcome);
    }

    /**
     * Apply a vendor outcome. Idempotent: a purchase that is already success or
     * failed is returned untouched, so racing callers cannot double-refund.
     */
    public function settle(Purchase $p, VendorOutcome $outcome, bool $fromReconcile = false): Purchase
    {
        $settled = DB::transaction(function () use ($p, $outcome, $fromReconcile) {
            $locked = Purchase::query()->lockForUpdate()->findOrFail($p->id);

            if ($locked->isFinal()) {
                return $locked;
            }

            switch ($outcome->status) {
                case VendorOutcome::SUCCESS:
                    $locked->update([
                        'status'           => Purchase::STATUS_SUCCESS,
                        // Keep the reference we already hold: a success decided without a
                        // vendor reply (sandbox webhook, manual resolution) carries none.
                        'vendor_reference' => $outcome->reference ?? $locked->vendor_reference,
                        'vendor_message'   => $outcome->message ? mb_substr($outcome->message, 0, 255) : null,
                        'vendor_data'      => $outcome->data ?: null,
                        'token'            => $outcome->token,
                        'failure_reason'   => null,
                        'last_checked_at'  => now(),
                        'settled_at'       => now(),
                    ]);
                    break;

                case VendorOutcome::FAILED:
                    $refund = $this->refundIfCharged($locked);
                    $locked->update([
                        'status'                => Purchase::STATUS_FAILED,
                        'failure_reason'        => $outcome->message ? mb_substr($outcome->message, 0, 255) : 'The purchase could not be completed.',
                        'vendor_message'        => $outcome->message ? mb_substr($outcome->message, 0, 255) : null,
                        'refund_transaction_id' => $refund?->id,
                        'last_checked_at'       => now(),
                        'settled_at'            => now(),
                    ]);
                    break;

                default: // PENDING: unknown. Keep the money held, keep asking.
                    $locked->update([
                        'status'          => $locked->status === Purchase::STATUS_NEEDS_REVIEW ? Purchase::STATUS_NEEDS_REVIEW : Purchase::STATUS_PENDING,
                        'vendor_reference' => $outcome->reference ?? $locked->vendor_reference,
                        'vendor_message'  => $outcome->message ? mb_substr($outcome->message, 0, 255) : $locked->vendor_message,
                        'attempts'        => $locked->attempts + ($fromReconcile ? 1 : 0),
                        'last_checked_at' => now(),
                    ]);
            }

            return $locked;
        });

        // A customer who already got an HTTP answer does not need a push; one
        // whose order was pending does.
        if ($fromReconcile && $settled->isFinal()) {
            DB::afterCommit(fn () => $this->notifySettled($settled));
        }

        return $settled;
    }

    private function refundIfCharged(Purchase $p): ?Transaction
    {
        if (! $p->debit_transaction_id) {
            return null; // never charged
        }

        $debit = Transaction::query()->find($p->debit_transaction_id);

        return $debit
            ? WalletService::reverse($debit, 'Refund - ' . ($p->meta['service_name'] ?? $p->service) . ' purchase failed')
            : null;
    }

    private function notifySettled(Purchase $p): void
    {
        try {
            $name = $p->meta['service_name'] ?? ucfirst($p->service);
            $ok = $p->status === Purchase::STATUS_SUCCESS;

            app(NotificationService::class)->send(
                User::findOrFail($p->user_id),
                $ok ? "{$name} successful" : "{$name} failed",
                $ok
                    ? "Your {$name} purchase went through."
                    : "Your {$name} purchase could not be completed. Your wallet has been refunded.",
                'transaction',
                ['purchase' => $p->request_id, 'status' => $p->status],
            );
        } catch (\Throwable $e) {
            Log::warning("[purchase {$p->id}] notification failed: " . $e->getMessage());
        }
    }

    // ── Reconciliation (run by the scheduler) ─────────────────────────────

    /**
     * Requery every purchase whose outcome we do not know, refund orders that
     * provably never reached the vendor, and escalate the ones that stay
     * unresolved. Returns counts for logging.
     *
     * @return array<string,int>
     */
    public function reconcile(int $limit = 100): array
    {
        $stats = ['abandoned' => 0, 'success' => 0, 'failed' => 0, 'still_pending' => 0, 'escalated' => 0];

        // 1. Orders stuck in `created` (process died before the debit committed
        //    or before anything happened). The debit and the `debited` marker
        //    commit together, so a `created` order was never submitted.
        Purchase::query()
            ->where('status', Purchase::STATUS_CREATED)
            ->where('created_at', '<=', now()->subMinutes(2))
            ->limit($limit)->get()
            ->each(function (Purchase $p) use (&$stats) {
                $p->update(['status' => Purchase::STATUS_FAILED, 'failure_reason' => 'abandoned', 'settled_at' => now()]);
                $stats['abandoned']++;
            });

        // 2. Orders whose outcome we do not know.
        $review = (int) config('vtu.review_after_minutes');

        Purchase::query()
            ->whereIn('status', [Purchase::STATUS_DEBITED, Purchase::STATUS_PENDING])
            ->where('submitted_at', '<=', now()->subSeconds(60))
            ->orderBy('updated_at')
            ->limit($limit)->get()
            ->each(function (Purchase $p) use (&$stats, $review) {
                if (! $this->isDue($p)) {
                    return;
                }

                if ($p->submitted_at->lte(now()->subMinutes($review))) {
                    $p->update(['status' => Purchase::STATUS_NEEDS_REVIEW, 'last_checked_at' => now()]);
                    Log::critical("[purchase {$p->id}] {$p->request_id} unresolved for over {$review} minutes (user {$p->user_id}, ₦{$p->amount}). Needs manual review.");
                    $stats['escalated']++;

                    return;
                }

                try {
                    $outcome = $this->gateway->requery($p);
                } catch (\Throwable $e) {
                    Log::warning("[purchase {$p->id}] requery threw: " . $e->getMessage());
                    $outcome = VendorOutcome::pending();
                }

                $after = $this->settle($p, $outcome, fromReconcile: true);

                match ($after->status) {
                    Purchase::STATUS_SUCCESS => $stats['success']++,
                    Purchase::STATUS_FAILED  => $stats['failed']++,
                    default                  => $stats['still_pending']++,
                };
            });

        return $stats;
    }

    /** Exponential backoff between requeries: 30s, 60s, 2m ... capped at 15m. */
    private function isDue(Purchase $p): bool
    {
        if ($p->last_checked_at === null) {
            return true;
        }

        $wait = min(30 * (2 ** min($p->attempts, 6)), 900);

        return $p->last_checked_at->lte(now()->subSeconds($wait));
    }

    /**
     * Ask the vendor about one order right now and apply the answer. Used when
     * a webhook says something changed; the webhook only triggers this, the
     * vendor's own record is what we act on.
     */
    public function checkNow(Purchase $p): Purchase
    {
        if ($p->isFinal()) {
            return $p;
        }

        try {
            $outcome = $this->gateway->requery($p);
        } catch (\Throwable $e) {
            Log::warning("[purchase {$p->id}] check-now requery threw: " . $e->getMessage());
            $outcome = VendorOutcome::pending();
        }

        return $this->settle($p, $outcome, fromReconcile: true);
    }

    /**
     * Manual resolution of an order a human has investigated (usually
     * needs_review). Goes through settle(), so it cannot double-refund.
     */
    public function resolveManually(Purchase $p, string $action, string $note): Purchase
    {
        $outcome = match ($action) {
            'success' => VendorOutcome::success("Resolved manually: {$note}"),
            'refund'  => VendorOutcome::failed("Resolved manually: {$note}"),
            default   => throw new \InvalidArgumentException("Unknown action '{$action}' (use success or refund)."),
        };

        return $this->settle($p, $outcome, fromReconcile: true);
    }
}
