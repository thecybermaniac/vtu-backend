<?php

use App\Contracts\VendorGateway;
use App\Models\Purchase;
use App\Models\Transaction;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PurchaseService;
use App\Services\WalletService;
use App\Support\VendorOutcome;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeGateway;

beforeEach(function () {
    $this->notifications = $this->mock(NotificationService::class);
    $this->notifications->shouldReceive('send')->andReturnNull();

    $this->user = User::factory()->create();
    WalletService::credit($this->user, 100_000, 'Seed', notify: false); // ₦1,000
});

/** Bind a scripted vendor and return it together with the service under test. */
function vendor(VendorOutcome $purchase, array $requery = []): array
{
    $gateway = new FakeGateway($purchase, $requery);
    app()->instance(VendorGateway::class, $gateway);

    return [$gateway, app(PurchaseService::class)];
}

function order(array $override = []): array
{
    return array_merge([
        'service' => 'airtime', 'provider' => 'mtn', 'customer_ref' => '08031234567',
        'amount_kobo' => 20_000, 'description' => 'Airtime purchase', 'service_name' => 'MTN Airtime',
    ], $override);
}

/** Place a purchase whose vendor outcome is unknown, then age it. */
function pendingPurchase(User $user, PurchaseService $service, string $key = 'key-pending-1', int $ageSeconds = 300): Purchase
{
    [$p] = $service->place($user, $key, order());
    // Age the order the way real time would: both when it was sent and when we last looked.
    $p->update([
        'submitted_at'    => now()->subSeconds($ageSeconds),
        'last_checked_at' => now()->subSeconds($ageSeconds),
    ]);

    return $p->fresh();
}

it('keeps the money held and the order pending when the vendor outcome is unknown', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending('timeout'));

    [$p] = $service->place($this->user, 'key-1-abcdef', order());

    expect($p->status)->toBe(Purchase::STATUS_PENDING)
        ->and($this->user->fresh()->balance_kobo)->toBe(80_000)
        ->and(Transaction::where('category', 'airtime_refund')->count())->toBe(0);
});

it('settles a pending order as success when the requery confirms delivery', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending(), [VendorOutcome::success('ok', 'ORD-1')]);
    $p = pendingPurchase($this->user, $service);

    $stats = $service->reconcile();

    expect($stats['success'])->toBe(1)
        ->and($p->fresh()->status)->toBe(Purchase::STATUS_SUCCESS)
        ->and($p->fresh()->vendor_reference)->toBe('ORD-1')
        ->and($this->user->fresh()->balance_kobo)->toBe(80_000) // charge stands
        ->and($gateway->requeryCalls)->toBe([$p->request_id]);
});

it('refunds a pending order exactly once when the requery says it failed', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending(), [VendorOutcome::failed('Provider could not deliver')]);
    $p = pendingPurchase($this->user, $service);

    $service->reconcile();
    $service->reconcile(); // a second pass must do nothing

    $p = $p->fresh();
    expect($p->status)->toBe(Purchase::STATUS_FAILED)
        ->and($p->refund_transaction_id)->not->toBeNull()
        ->and($this->user->fresh()->balance_kobo)->toBe(100_000)
        ->and(Transaction::where('category', 'airtime_refund')->count())->toBe(1);
});

it('notifies the customer when a pending order is settled in the background', function () {
    $notifications = $this->mock(NotificationService::class);
    // Mockery matches in definition order: the specific expectation must come first.
    $notifications->shouldReceive('send')->withArgs(fn ($u, $title) => str_contains($title, 'successful'))->once();
    $notifications->shouldReceive('send')->andReturnNull(); // everything else, e.g. the wallet debit push

    [$gateway, $service] = vendor(VendorOutcome::pending(), [VendorOutcome::success('ok')]);
    pendingPurchase($this->user, $service);

    $service->reconcile();
});

it('leaves an order pending and backs off when the vendor still does not know', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending(), [VendorOutcome::pending('still processing')]);
    $p = pendingPurchase($this->user, $service);

    $service->reconcile();
    $service->reconcile(); // immediately again: backoff means no second requery

    expect($p->fresh()->status)->toBe(Purchase::STATUS_PENDING)
        ->and($p->fresh()->attempts)->toBe(1)
        ->and($gateway->requeryCalls)->toHaveCount(1)
        ->and($this->user->fresh()->balance_kobo)->toBe(80_000);
});

it('does not requery an order submitted moments ago', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending());
    pendingPurchase($this->user, $service, ageSeconds: 10);

    $service->reconcile();

    expect($gateway->requeryCalls)->toBe([]);
});

it('escalates an order that stays unresolved too long, without refunding it', function () {
    config(['vtu.review_after_minutes' => 120]);
    [$gateway, $service] = vendor(VendorOutcome::pending(), [VendorOutcome::pending()]);
    $p = pendingPurchase($this->user, $service, ageSeconds: 121 * 60);

    Log::shouldReceive('critical')->once();
    Log::shouldReceive('warning', 'info', 'error')->zeroOrMoreTimes();

    $stats = $service->reconcile();

    expect($stats['escalated'])->toBe(1)
        ->and($p->fresh()->status)->toBe(Purchase::STATUS_NEEDS_REVIEW)
        ->and($this->user->fresh()->balance_kobo)->toBe(80_000)
        ->and($gateway->requeryCalls)->toBe([]);
});

it('lets a human refund a needs_review order once, and not twice', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending());
    $p = pendingPurchase($this->user, $service);
    $p->update(['status' => Purchase::STATUS_NEEDS_REVIEW]);

    $service->resolveManually($p->fresh(), 'refund', 'confirmed not delivered');
    $service->resolveManually($p->fresh(), 'refund', 'clicked twice');

    expect($p->fresh()->status)->toBe(Purchase::STATUS_FAILED)
        ->and($this->user->fresh()->balance_kobo)->toBe(100_000)
        ->and(Transaction::where('category', 'airtime_refund')->count())->toBe(1);
});

it('lets a human mark a needs_review order delivered', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending());
    $p = pendingPurchase($this->user, $service);
    $p->update(['status' => Purchase::STATUS_NEEDS_REVIEW]);

    $service->resolveManually($p->fresh(), 'success', 'seen in vtu.ng dashboard');

    expect($p->fresh()->status)->toBe(Purchase::STATUS_SUCCESS)
        ->and($this->user->fresh()->balance_kobo)->toBe(80_000);
});

it('rejects an unknown manual resolution', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending());
    $p = pendingPurchase($this->user, $service);

    expect(fn () => $service->resolveManually($p, 'shrug', 'x'))->toThrow(InvalidArgumentException::class);
});

it('closes an order stuck in created without moving any money', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending());
    $p = Purchase::create([
        'user_id' => $this->user->id, 'service' => 'airtime', 'provider' => 'mtn', 'customer_ref' => '0803',
        'amount_kobo' => 20_000, 'status' => Purchase::STATUS_CREATED, 'request_id' => 'ez_stuck1',
        'idempotency_key' => 'stuck-key-1', 'fingerprint' => 'x',
    ]);
    $p->forceFill(['created_at' => now()->subMinutes(5)])->save();

    $stats = $service->reconcile();

    expect($stats['abandoned'])->toBe(1)
        ->and($p->fresh()->status)->toBe(Purchase::STATUS_FAILED)
        ->and($p->fresh()->failure_reason)->toBe('abandoned')
        ->and($this->user->fresh()->balance_kobo)->toBe(100_000)
        ->and($gateway->requeryCalls)->toBe([]);
});

it('never reverses a settled order a second time, however many settles race', function () {
    [$gateway, $service] = vendor(VendorOutcome::failed('rejected'));

    [$p] = $service->place($this->user, 'key-race-1', order());
    $service->settle($p, VendorOutcome::failed('again'));
    $service->settle($p, VendorOutcome::failed('and again'));

    expect($this->user->fresh()->balance_kobo)->toBe(100_000)
        ->and(Transaction::where('category', 'airtime_refund')->count())->toBe(1);
});

it('does not let a late success overwrite a refund already given', function () {
    [$gateway, $service] = vendor(VendorOutcome::failed('rejected'));
    [$p] = $service->place($this->user, 'key-late-1', order());

    $after = $service->settle($p, VendorOutcome::success('delivered after all'));

    expect($after->status)->toBe(Purchase::STATUS_FAILED)
        ->and($this->user->fresh()->balance_kobo)->toBe(100_000);
});


it('keeps the vendor reference when an order is settled by an outcome that carries none', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending('processing', 'BILL-REF-1'));
    [$p] = $service->place($this->user, 'key-ref-keep-1', order());
    expect($p->fresh()->vendor_reference)->toBe('BILL-REF-1');

    // e.g. a sandbox webhook, or a person resolving it by hand: success with no reference of its own.
    $service->settle($p->fresh(), VendorOutcome::success('Sandbox: simulated delivery'));

    expect($p->fresh()->status)->toBe(Purchase::STATUS_SUCCESS)
        ->and($p->fresh()->vendor_reference)->toBe('BILL-REF-1');
});

it('keeps the vendor reference when a person resolves an order by hand', function () {
    [$gateway, $service] = vendor(VendorOutcome::pending('processing', 'BILL-REF-2'));
    [$p] = $service->place($this->user, 'key-ref-keep-2', order());

    $service->resolveManually($p->fresh(), 'success', 'seen in the vtu.ng dashboard');

    expect($p->fresh()->vendor_reference)->toBe('BILL-REF-2');
});
