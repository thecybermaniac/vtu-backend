<?php

namespace App\Providers;

use App\Contracts\OtpGateway;
use App\Contracts\VendorGateway;
use App\Services\InfobipVerifyGateway;
use App\Services\TwilioVerifyGateway;
use App\Support\CallPacer;
use App\Services\VtuNgV1Gateway;
use App\Services\VtuNgV2Gateway;
use App\Support\Phone;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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

        // One-time codes (signup, PIN reset, changing phone/email). Swap to change provider.
        $this->app->bind(OtpGateway::class, fn ($app) => match (config('services.otp.driver')) {
            'twilio' => $app->make(TwilioVerifyGateway::class),
            default  => $app->make(InfobipVerifyGateway::class),
        });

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

        // Who a request is "from" for throttling: the signed-in user, else the number being
        // asked about (so changing address does not reset it), else the address.
        $who = fn (Request $r) => $r->user()?->id
            ? 'user:' . $r->user()->id
            : ($r->filled('phone') ? 'phone:' . Phone::key($r->input('phone')) : 'ip:' . $r->ip());

        // Sending a code costs money (and can be used to harass or to pump premium SMS).
        RateLimiter::for('otp-send', fn (Request $r) => [
            Limit::perMinutes(10, 3)->by('otp-send|' . $who($r)),
            Limit::perHour(10)->by('otp-send-ip|' . $r->ip()),
        ]);

        // Checking a code is the thing being guessed.
        RateLimiter::for('otp-verify', fn (Request $r) => [
            Limit::perMinutes(10, 5)->by('otp-verify|' . $who($r)),
            Limit::perHour(30)->by('otp-verify-ip|' . $r->ip()),
        ]);

        // Plain flood protection for login/signup. The real brute-force defence is LoginGuard.
        RateLimiter::for('auth-flood', fn (Request $r) => Limit::perMinute(30)->by('auth-flood|' . $r->ip()));

        // Everything behind a login.
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by($r->user()?->id ?: $r->ip()));
    }
}
