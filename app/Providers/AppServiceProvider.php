<?php

namespace App\Providers;

use App\Contracts\VendorGateway;
use App\Support\CallPacer;
use App\Services\VtuNgV1Gateway;
use App\Services\VtuNgV2Gateway;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Sandbox keys allow 10 requests a minute; the sandbox check paces itself to stay one under.
        $this->app->bind(CallPacer::class, fn () => CallPacer::real(9));

        // The vendor behind purchases, chosen by VTU_DRIVER ("v1" = api.vtu.ng, "v2" = legacy
        // wp-json API). Add another class here to change vendor.
        $this->app->bind(VendorGateway::class, fn ($app) => match (config('services.vtu.driver')) {
            'v2'    => $app->make(VtuNgV2Gateway::class),
            default => $app->make(VtuNgV1Gateway::class),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A non-fillable attribute passed to fill()/update() used to be dropped
        // without a trace (it hid the wallet bug). Fail loudly everywhere but
        // production so it is caught in development, CI and staging.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
    }
}
