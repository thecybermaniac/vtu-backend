<?php

use App\Models\Purchase;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\WalletService;
use App\Support\CallPacer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const E2E_SECRET = 'whsec_e2e_test';

beforeEach(function () {
    Cache::flush();
    $this->mock(NotificationService::class)->shouldReceive('send')->andReturnNull();

    config(['services.vtu' => [
        'driver' => 'v1', 'api_key' => 'vtu_sk_test_x', 'base_url' => 'https://sandbox.vtu.ng/v1', 'webhook_secret' => E2E_SECRET,
    ]]);

    // The sandbox accepts every purchase as `processing`, with a reference ending in the phone's last 4 digits.
    Http::fake(['sandbox.vtu.ng/v1/bills/airtime' => fn ($r) => Http::response(['message' => 'ok', 'transaction' => [
        'reference' => 'SBX' . substr($r['phone'], -4) . strtoupper(\Illuminate\Support\Str::random(8)), 'status' => ['value' => 'processing', 'is_final' => false], 'metadata' => [],
    ]], 201)]);
});

function e2eDeliver($test, string $event, string $reference): void
{
    $raw = json_encode(['data' => ['reference' => $reference]]);

    $test->call('POST', '/api/webhooks/vtu', [], [], [], [
        'CONTENT_TYPE'             => 'application/json',
        'HTTP_X_VTU_EVENT'         => $event,
        'HTTP_X_VTU_SIGNATURE_256' => hash_hmac('sha256', $raw, E2E_SECRET),
    ], $raw);
}

/**
 * A "pacer" whose sleep is the moment the sandbox's webhooks arrive, exactly as
 * documented: …0000 → failed + refunded, …9999 → nothing, anything else → completed.
 */
function webhookDeliveringPacer($test, array $only = ['completed', 'refunded']): CallPacer
{
    $delivered = false;

    return new CallPacer(10_000, fn () => microtime(true), function () use ($test, &$delivered, $only) {
        if ($delivered) {
            return;
        }
        $delivered = true;

        foreach (Purchase::whereNotNull('vendor_reference')->get() as $p) {
            $last4 = substr($p->customer_ref, -4);

            if ($last4 === '9999') {
                continue;
            }
            if ($last4 === '0000' && in_array('refunded', $only, true)) {
                e2eDeliver($test, 'transaction.failed', $p->vendor_reference);
                e2eDeliver($test, 'transaction.refunded', $p->vendor_reference);
            } elseif ($last4 !== '0000' && in_array('completed', $only, true)) {
                e2eDeliver($test, 'transaction.completed', $p->vendor_reference);
            }
        }
    });
}

function e2e(array $opts = []): array
{
    $exit = Artisan::call('vtu:sandbox-e2e', $opts + ['--wait' => 30, '--poll' => 1]);

    return [$exit, Artisan::output()];
}

// ── Guard rails ───────────────────────────────────────────────────────────

it('refuses to run against the live API', function () {
    config(['services.vtu.base_url' => 'https://api.vtu.ng/v1']);
    Http::fake();

    [$exit, $out] = e2e();

    expect($exit)->toBe(1)->and($out)->toContain('Refusing to run: VTU_BASE_URL is not the sandbox host');
    Http::assertNothingSent();
    expect(User::count())->toBe(0);
});

it('refuses to run in production: it creates a user and credits a wallet', function () {
    app()->detectEnvironment(fn () => 'production');

    [$exit, $out] = e2e();

    expect($exit)->toBe(1)->and($out)->toContain('production environment')->and(User::count())->toBe(0);
});

it('tells you the webhook URL to register and warns when no webhook secret is set', function () {
    config(['services.vtu.webhook_secret' => '']);
    app()->instance(CallPacer::class, new CallPacer(10_000, fn () => microtime(true), fn () => null));

    [, $out] = e2e(['--wait' => 0]); // only the banner matters here

    expect($out)->toContain('/api/webhooks/vtu')->and($out)->toContain('ngrok')->and($out)->toContain('VTU_WEBHOOK_SECRET is empty');
});

// ── The real thing: purchase → webhook → settlement ──────────────────────

it('passes when the sandbox webhooks settle each order as documented', function () {
    app()->instance(CallPacer::class, webhookDeliveringPacer($this));

    [$exit, $out] = e2e();

    expect($exit)->toBe(0)
        ->and($out)->toContain('completed expected success  got success  ✓')
        ->and($out)->toContain('refunded  expected failed   got failed   ✓')
        ->and($out)->toContain('stuck     expected pending  got pending  ✓')
        ->and($out)->toContain('wallet')
        ->and($out)->toContain('All checks passed');

    $user = User::where('phone', '+2349000000001')->first();
    expect($user)->not->toBeNull()
        // ₦1,000 funds - ₦100 (completed stays charged) - ₦100 (stuck stays held); the refunded ₦100 came back
        ->and($user->balance_kobo)->toBe(80_000)
        ->and(Purchase::where('customer_ref', '08031230000')->first()->refund_transaction_id)->not->toBeNull();
});

it('shows each state change as the webhooks arrive', function () {
    app()->instance(CallPacer::class, webhookDeliveringPacer($this));

    [, $out] = e2e();

    expect($out)->toContain('completed: pending → success')->and($out)->toContain('refunded: pending → failed');
});

it('fails with a checklist when no webhook ever arrives', function () {
    // The default pacer would really sleep; here nothing is delivered and no time passes.
    app()->instance(CallPacer::class, new CallPacer(10_000, fn () => microtime(true), fn () => null));

    [$exit, $out] = e2e(['--wait' => 0]);

    expect($exit)->toBe(1)
        ->and($out)->toContain('No webhook settled: completed, refunded')
        ->and($out)->toContain('reachable from the internet')
        ->and($out)->toContain('[vtu:webhook] rejected')
        ->and($out)->toContain('Do not go live');

    // Nothing was lost: the money is simply held while the orders are pending.
    expect(Purchase::where('status', 'pending')->count())->toBe(3);
});

it('names the orders whose webhook is missing when only some arrive', function () {
    app()->instance(CallPacer::class, webhookDeliveringPacer($this, only: ['completed']));

    [$exit, $out] = e2e(['--wait' => 1]);

    expect($exit)->toBe(1)
        ->and($out)->toContain('completed expected success  got success  ✓')
        ->and($out)->toContain('refunded  expected failed   got pending  ✗')
        ->and($out)->toContain('No webhook settled: refunded');
});

it('reports why when the vendor rejects the purchases themselves', function () {
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['sandbox.vtu.ng/v1/bills/airtime' => Http::response(['error' => ['code' => 'validation_failed', 'message' => 'bad number']], 422)]);
    app()->instance(CallPacer::class, new CallPacer(10_000, fn () => microtime(true), fn () => null));

    [$exit, $out] = e2e(['--wait' => 0]);

    expect($exit)->toBe(1)->and($out)->toContain('the vendor rejected it: bad number');
});

// ── Whose wallet ──────────────────────────────────────────────────────────

it('buys as an existing user when asked, without creating a tester', function () {
    $user = User::factory()->create();
    WalletService::credit($user, 500_000, 'Seed', notify: false);
    app()->instance(CallPacer::class, webhookDeliveringPacer($this));

    [$exit, $out] = e2e(['--user' => $user->id]);

    expect($exit)->toBe(0)
        ->and(User::where('phone', '+2349000000001')->exists())->toBeFalse()
        ->and($user->fresh()->balance_kobo)->toBe(480_000); // ₦5,000 - ₦200 net
});

it('reuses and tops up the tester instead of creating a second one', function () {
    app()->instance(CallPacer::class, webhookDeliveringPacer($this));
    e2e();

    app()->instance(CallPacer::class, webhookDeliveringPacer($this));
    e2e();

    expect(User::where('phone', '+2349000000001')->count())->toBe(1);
});

it('says so when the user does not exist', function () {
    [$exit, $out] = e2e(['--user' => 9999]);

    expect($exit)->toBe(1)->and($out)->toContain('No such user');
});
