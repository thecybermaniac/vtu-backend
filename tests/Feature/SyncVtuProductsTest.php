<?php

use App\Models\Product;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.vtu' => ['driver' => 'v1', 'api_key' => 'vtu_sk_live_x', 'base_url' => 'https://api.vtu.ng/v1', 'webhook_secret' => 'x']]);
});

function plansResponse(array $plans): \GuzzleHttp\Promise\PromiseInterface
{
    return Http::response(['data' => $plans]);
}

/** Fake every plan endpoint: $data applies to all data networks, $tv to all cable providers. */
function fakePlans(array $data, array $tv = []): void
{
    // Http::fake keeps the FIRST matching stub, so start from a clean factory to let a test change the vendor's answer.
    Http::swap(new \Illuminate\Http\Client\Factory());

    Http::fake([
        'api.vtu.ng/v1/bills/data-plans*'      => plansResponse($data),
        'api.vtu.ng/v1/bills/cable-packages*'  => $tv ? plansResponse($tv) : Http::response(['data' => []]),
    ]);
}

const PLANS = [
    ['variation_code' => 'mtn-1gb-350', 'name' => 'MTN 1GB Daily', 'amount' => 350, 'fixed_price' => true],
    ['variation_code' => 'mtn-10gb-30d', 'name' => 'MTN 10GB - 30 Days', 'amount' => '3,000.00', 'fixed_price' => true],
    ['variation_code' => 'mtn-bad', 'name' => 'No price', 'amount' => null],
];

it('creates products at the vendor price, keeping the cost, and derives category and validity', function () {
    fakePlans(PLANS);

    $this->artisan('products:sync-vtu')->assertFailed(); // tv lists were empty: reported, not hidden

    $daily = Product::where(['source' => 'v1', 'service' => 'data', 'provider' => 'mtn', 'vendor_code' => 'mtn-1gb-350'])->first();
    expect($daily->price_kobo)->toBe(35_000)
        ->and($daily->cost_kobo)->toBe(35_000)
        ->and($daily->category)->toBe('daily')
        ->and($daily->active)->toBeTrue();

    $monthly = Product::where('vendor_code', 'mtn-10gb-30d')->where('provider', 'mtn')->first();
    expect($monthly->price_kobo)->toBe(300_000)->and($monthly->category)->toBe('monthly')->and($monthly->validity)->toBe('30 days');

    expect(Product::where('vendor_code', 'mtn-bad')->exists())->toBeFalse();
});

it('maps 9mobile to the t2mobile network when asking the vendor', function () {
    fakePlans(PLANS);

    $this->artisan('products:sync-vtu');

    Http::assertSent(fn ($r) => str_contains($r->url(), 'data-plans') && ($r['network'] ?? null) === 't2mobile');
    expect(Product::where('provider', '9mobile')->count())->toBe(2);
});

it('adds the markup to new products only', function () {
    fakePlans(PLANS);

    $this->artisan('products:sync-vtu', ['--markup' => 10]);

    expect(Product::where('provider', 'mtn')->where('vendor_code', 'mtn-1gb-350')->first()->price_kobo)->toBe(38_500)
        ->and(Product::where('provider', 'mtn')->where('vendor_code', 'mtn-1gb-350')->first()->cost_kobo)->toBe(35_000);
});

it('does not change the selling price of an existing product unless asked', function () {
    fakePlans(PLANS);
    $this->artisan('products:sync-vtu');
    Product::where('provider', 'mtn')->where('vendor_code', 'mtn-1gb-350')->update(['price_kobo' => 40_000]); // a price you chose

    $this->artisan('products:sync-vtu');
    expect(Product::where('provider', 'mtn')->where('vendor_code', 'mtn-1gb-350')->first()->price_kobo)->toBe(40_000);

    $this->artisan('products:sync-vtu', ['--update-prices' => true, '--markup' => 5]);
    expect(Product::where('provider', 'mtn')->where('vendor_code', 'mtn-1gb-350')->first()->price_kobo)->toBe(36_750);
});

it('deactivates a plan when the vendor raises its price above what you sell it for', function () {
    fakePlans(PLANS);
    $this->artisan('products:sync-vtu');

    fakePlans([['variation_code' => 'mtn-1gb-350', 'name' => 'MTN 1GB Daily', 'amount' => 420]] + PLANS);
    $this->artisan('products:sync-vtu')->expectsOutputToContain('below cost');

    $p = Product::where('provider', 'mtn')->where('vendor_code', 'mtn-1gb-350')->first();
    expect($p->active)->toBeFalse()->and($p->cost_kobo)->toBe(42_000)->and($p->price_kobo)->toBe(35_000);
});

it('deactivates plans the vendor no longer lists', function () {
    fakePlans(PLANS);
    $this->artisan('products:sync-vtu');

    fakePlans([PLANS[0]]);
    $this->artisan('products:sync-vtu');

    expect(Product::where('provider', 'mtn')->where('vendor_code', 'mtn-1gb-350')->first()->active)->toBeTrue()
        ->and(Product::where('provider', 'mtn')->where('vendor_code', 'mtn-10gb-30d')->first()->active)->toBeFalse();
});

it('never deactivates anything because of a failed or empty answer', function () {
    fakePlans(PLANS);
    $this->artisan('products:sync-vtu');

    Http::fake(['api.vtu.ng/v1/*' => Http::response('', 503)]);
    $this->artisan('products:sync-vtu')->assertFailed();

    expect(Product::where('active', false)->count())->toBe(0);
});

it('leaves legacy v2 products untouched', function () {
    Product::create(['source' => 'v2', 'service' => 'data', 'provider' => 'mtn', 'vendor_code' => '2682', 'name' => 'legacy', 'price_kobo' => 10_000, 'active' => true]);
    fakePlans(PLANS);

    $this->artisan('products:sync-vtu');

    expect(Product::where('source', 'v2')->first()->active)->toBeTrue();
});

it('imports TV packages and accepts the plan list in other likely positions', function () {
    Http::fake([
        'api.vtu.ng/v1/bills/data-plans*'     => Http::response(['data' => ['plans' => [PLANS[0]]]]),
        'api.vtu.ng/v1/bills/cable-packages*' => Http::response(['packages' => [['variation_code' => 'dstv-padi', 'name' => 'DStv Padi', 'amount' => ['raw' => 4400.0, 'currency' => 'NGN']]]]),
    ]);

    $this->artisan('products:sync-vtu')->assertSuccessful();

    expect(Product::where(['service' => 'tv', 'provider' => 'dstv', 'vendor_code' => 'dstv-padi'])->first()->price_kobo)->toBe(440_000)
        ->and(Product::where(['service' => 'data', 'provider' => 'glo'])->count())->toBe(1);
});

it('writes nothing on a dry run', function () {
    fakePlans(PLANS);

    $this->artisan('products:sync-vtu', ['--dry-run' => true]);

    expect(Product::count())->toBe(0);
});

it('refuses to sync from the sandbox into a real catalog', function () {
    config(['services.vtu.base_url' => 'https://sandbox.vtu.ng/v1']);
    Http::fake();

    $this->artisan('products:sync-vtu')->expectsOutputToContain('SANDBOX')->assertFailed();

    Http::assertNothingSent();
    expect(Product::count())->toBe(0);
});

it('allows a sandbox sync only when explicitly asked', function () {
    config(['services.vtu.base_url' => 'https://sandbox.vtu.ng/v1']);
    Http::fake(['sandbox.vtu.ng/v1/bills/data-plans*' => plansResponse([['variation_code' => 'sbx_mtn-1gb', 'name' => 'MTN 1GB Daily', 'amount' => 350]]), 'sandbox.vtu.ng/v1/bills/cable-packages*' => plansResponse([])]);

    $this->artisan('products:sync-vtu', ['--allow-sandbox' => true]);

    expect(Product::where('vendor_code', 'sbx_mtn-1gb')->exists())->toBeTrue();
});
