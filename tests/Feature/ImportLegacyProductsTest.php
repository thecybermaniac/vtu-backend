<?php

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::create('data_variations', function ($t) {
        $t->increments('id');
        $t->integer('variation_id');
        $t->string('bundle_name');
        $t->string('service_id');
        $t->string('validity')->nullable();
        $t->string('category')->nullable();
        $t->string('price')->nullable();
        $t->string('sale_price')->nullable();
        $t->string('source_id')->nullable();
    });
    Schema::create('tv_variations', function ($t) {
        $t->increments('id');
        $t->integer('variation_id');
        $t->string('service_name')->nullable();
        $t->string('service_id');
        $t->string('package_name');
        $t->string('price')->nullable();
        $t->string('availability')->nullable();
    });

    // One insert per row: the rows deliberately have different columns.
    foreach ([
        ['variation_id' => 1, 'bundle_name' => '1.5GB Daily', 'service_id' => 'MTN', 'validity' => '1 Day', 'category' => 'Daily', 'price' => '800', 'sale_price' => '750'],
        ['variation_id' => 2, 'bundle_name' => '10GB Monthly', 'service_id' => 'mtn', 'validity' => '30 Days', 'category' => 'monthly', 'price' => '₦3,000.00', 'sale_price' => '3,000'],
        ['variation_id' => 3, 'bundle_name' => 'No price', 'service_id' => 'glo', 'price' => '', 'sale_price' => null],
        ['variation_id' => 4, 'bundle_name' => 'Zero price', 'service_id' => 'glo', 'price' => '0', 'sale_price' => '0'],
        ['variation_id' => 5, 'bundle_name' => 'Only list price', 'service_id' => 'airtel', 'price' => '500', 'sale_price' => null],
    ] as $row) {
        DB::table('data_variations')->insert($row);
    }
    foreach ([
        ['variation_id' => 77, 'service_id' => 'DSTV', 'package_name' => 'Compact', 'price' => '15700', 'availability' => 'Available'],
        ['variation_id' => 78, 'service_id' => 'dstv', 'package_name' => 'Old bouquet', 'price' => '9000', 'availability' => 'Unavailable'],
        ['variation_id' => 79, 'service_id' => 'gotv', 'package_name' => 'Broken', 'price' => 'n/a', 'availability' => 'Available'],
    ] as $row) {
        DB::table('tv_variations')->insert($row);
    }
});

it('imports data plans, charging the sale price by default and keeping the list price for display', function () {
    $this->artisan('products:import-legacy')->assertSuccessful();

    $daily = Product::where('service', 'data')->where('provider', 'mtn')->where('vendor_code', '1')->first();
    expect($daily->price_kobo)->toBe(75_000)
        ->and($daily->list_price_kobo)->toBe(80_000)
        ->and($daily->category)->toBe('daily')
        ->and($daily->active)->toBeTrue();

    // Same sale and list price: nothing to strike through; formatting noise is stripped.
    $monthly = Product::where('vendor_code', '2')->first();
    expect($monthly->price_kobo)->toBe(300_000)->and($monthly->list_price_kobo)->toBeNull();

    // A plan with only a list price is charged that price.
    expect(Product::where('vendor_code', '5')->first()->price_kobo)->toBe(50_000);
});

it('charges the list price when asked to', function () {
    $this->artisan('products:import-legacy', ['--price-field' => 'list'])->assertSuccessful();

    expect(Product::where('vendor_code', '1')->first()->price_kobo)->toBe(80_000);
});

it('skips rows with no usable price and reports them', function () {
    $this->artisan('products:import-legacy')
        ->expectsOutputToContain('skipped')
        ->assertSuccessful();

    expect(Product::where('provider', 'glo')->count())->toBe(0)
        ->and(Product::where('service', 'tv')->where('vendor_code', '79')->exists())->toBeFalse();
});

it('imports TV packages and keeps unavailable ones inactive', function () {
    $this->artisan('products:import-legacy')->assertSuccessful();

    expect(Product::where('vendor_code', '77')->first()->active)->toBeTrue()
        ->and(Product::where('vendor_code', '77')->first()->price_kobo)->toBe(1_570_000)
        ->and(Product::where('vendor_code', '78')->first()->active)->toBeFalse();
});

it('writes nothing on a dry run', function () {
    $this->artisan('products:import-legacy', ['--dry-run' => true])
        ->expectsOutputToContain('would be imported')
        ->assertSuccessful();

    expect(Product::count())->toBe(0);
});

it('can be re-run safely and picks up price changes without duplicating products', function () {
    $this->artisan('products:import-legacy')->assertSuccessful();
    $count = Product::count();

    DB::table('data_variations')->where('variation_id', 1)->update(['sale_price' => '700']);
    $this->artisan('products:import-legacy')->assertSuccessful();

    expect(Product::count())->toBe($count)
        ->and(Product::where('vendor_code', '1')->first()->price_kobo)->toBe(70_000);
});

it('rejects an invalid price field and tolerates missing legacy tables', function () {
    $this->artisan('products:import-legacy', ['--price-field' => 'bogus'])->assertFailed();

    Schema::drop('data_variations');
    Schema::drop('tv_variations');
    $this->artisan('products:import-legacy')->expectsOutputToContain('not found')->assertSuccessful();
});
