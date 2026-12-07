<?php

use App\Exceptions\InsufficientBalanceException;
use App\Models\Transaction;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\WalletService;

beforeEach(function () {
    // Wallet tests are about money, not push delivery.
    $this->notifications = $this->mock(NotificationService::class);
    $this->notifications->shouldReceive('send')->andReturnNull();
});

function fundedUser(int $kobo = 100_000): User
{
    $user = User::factory()->create();
    if ($kobo > 0) {
        WalletService::credit($user, $kobo, 'Seed funding', notify: false);
    }

    return $user->fresh();
}

it('persists a credit to the user balance', function () {
    $user = User::factory()->create();

    WalletService::credit($user, 100_000, 'Test funding');

    expect($user->fresh()->balance_kobo)->toBe(100_000)
        ->and($user->fresh()->balance)->toBe('1000.00');
});

it('persists a debit to the user balance', function () {
    $user = fundedUser(100_000);

    WalletService::debit($user, 30_000, 'Test purchase', 'airtime');

    expect($user->fresh()->balance_kobo)->toBe(70_000);
});

it('keeps the caller model in sync with the database', function () {
    $user = fundedUser(100_000);

    WalletService::debit($user, 25_000, 'Test purchase');

    expect($user->balance_kobo)->toBe(75_000);
});

it('refuses to overdraw and leaves no trace', function () {
    $user = fundedUser(10_000);
    $before = Transaction::count();

    expect(fn () => WalletService::debit($user, 10_001, 'Too much'))
        ->toThrow(InsufficientBalanceException::class);

    expect($user->fresh()->balance_kobo)->toBe(10_000)
        ->and(Transaction::count())->toBe($before);
});

it('only lets the first of two competing debits succeed', function () {
    $user = fundedUser(10_000);

    WalletService::debit($user, 7_000, 'First');

    expect(fn () => WalletService::debit($user, 7_000, 'Second'))
        ->toThrow(InsufficientBalanceException::class);

    expect($user->fresh()->balance_kobo)->toBe(3_000);
});

it('rejects zero and negative amounts', function (int $kobo) {
    $user = fundedUser(10_000);

    expect(fn () => WalletService::debit($user, $kobo, 'Bad'))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => WalletService::credit($user, $kobo, 'Bad'))
        ->toThrow(InvalidArgumentException::class);

    expect($user->fresh()->balance_kobo)->toBe(10_000);
})->with([0, -1, -50_000]);

it('keeps the ledger reconcilable with the stored balance', function () {
    $user = fundedUser(0);

    WalletService::credit($user, 50_000, 'Fund');
    WalletService::debit($user, 12_345, 'Buy 1');
    WalletService::credit($user, 1_000, 'Bonus');
    WalletService::debit($user, 4_000, 'Buy 2');

    $ledger = Transaction::where('user_id', $user->id)->get();
    $sum = $ledger->sum(fn ($t) => $t->type === 'credit' ? $t->amount_kobo : -$t->amount_kobo);

    expect($user->fresh()->balance_kobo)->toBe($sum)->toBe(34_655)
        ->and($ledger->last()->balance_after_kobo)->toBe(34_655);

    // each row chains onto the previous one
    $ledger->each(fn ($t) => expect($t->balance_after_kobo)->toBe(
        $t->type === 'credit' ? $t->balance_before_kobo + $t->amount_kobo : $t->balance_before_kobo - $t->amount_kobo
    ));
});

it('cannot have its balance written through mass assignment', function () {
    $user = fundedUser(10_000);

    // Strict mode (non-production) makes the discard loud…
    expect(fn () => $user->update(['balance_kobo' => 999_999_999]))
        ->toThrow(\Illuminate\Database\Eloquent\MassAssignmentException::class);

    expect($user->fresh()->balance_kobo)->toBe(10_000);
});

it('replays an idempotent request instead of moving money twice', function () {
    $user = fundedUser(100_000);

    $first  = WalletService::debit($user, 5_000, 'Buy', idempotencyKey: 'order-1');
    $second = WalletService::debit($user, 5_000, 'Buy', idempotencyKey: 'order-1');

    expect($second->id)->toBe($first->id)
        ->and($second->wasRecentlyCreated)->toBeFalse()
        ->and($user->fresh()->balance_kobo)->toBe(95_000);
});

it('rejects an idempotency key reused for a different amount', function () {
    $user = fundedUser(100_000);
    WalletService::debit($user, 5_000, 'Buy', idempotencyKey: 'order-1');

    expect(fn () => WalletService::debit($user, 6_000, 'Buy', idempotencyKey: 'order-1'))
        ->toThrow(InvalidArgumentException::class);

    expect($user->fresh()->balance_kobo)->toBe(95_000);
});

it('scopes idempotency keys per user', function () {
    $a = fundedUser(100_000);
    $b = fundedUser(100_000);

    WalletService::debit($a, 5_000, 'Buy', idempotencyKey: 'same-key');
    WalletService::debit($b, 5_000, 'Buy', idempotencyKey: 'same-key');

    expect($a->fresh()->balance_kobo)->toBe(95_000)
        ->and($b->fresh()->balance_kobo)->toBe(95_000);
});

it('reverses a debit exactly once', function () {
    $user = fundedUser(100_000);
    $debit = WalletService::debit($user, 20_000, 'Airtime', 'airtime');

    $refund  = WalletService::reverse($debit, 'Refund - vendor failed');
    $replay  = WalletService::reverse($debit->fresh(), 'Refund - vendor failed');

    expect($user->fresh()->balance_kobo)->toBe(100_000)
        ->and($replay->id)->toBe($refund->id)
        ->and($refund->type)->toBe('credit')
        ->and($refund->category)->toBe('airtime_refund')
        ->and($refund->reverses_transaction_id)->toBe($debit->id)
        ->and($debit->fresh()->status)->toBe(Transaction::STATUS_REVERSED)
        ->and(Transaction::where('reverses_transaction_id', $debit->id)->count())->toBe(1);
});

it('refuses to reverse a credit', function () {
    $user = User::factory()->create();
    $credit = WalletService::credit($user, 10_000, 'Fund');

    expect(fn () => WalletService::reverse($credit, 'Nope'))
        ->toThrow(InvalidArgumentException::class);
});

it('sends a notification once, after the money moved', function () {
    $user = User::factory()->create();
    $this->notifications = $this->mock(NotificationService::class);
    $this->notifications->shouldReceive('send')->once();

    WalletService::credit($user, 10_000, 'Fund', idempotencyKey: 'k1');
    WalletService::credit($user, 10_000, 'Fund', idempotencyKey: 'k1'); // replay: no second push
});
