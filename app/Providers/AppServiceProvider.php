<?php

namespace App\Providers;

use App\Contracts\VendorGateway;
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
        // The vendor behind purchases. Swap this binding to change vendor or API version.
        $this->app->bind(VendorGateway::class, VtuNgV2Gateway::class);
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
