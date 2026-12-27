<?php

namespace App\Services;

use App\Exceptions\InvalidCredentialsException;
use App\Exceptions\LoginThrottledException;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Every check of the account secret (the 6-digit PIN) goes through here: login,
 * changing the PIN, and confirming it before changing a phone or email. They all
 * share ONE failure counter per phone, so an attacker cannot get fresh guesses by
 * moving to another endpoint. Only failures are counted.
 *
 * Three counters (see config/security.php):
 *   pair  = this phone from this address   (stops one machine hammering)
 *   phone = this phone from anywhere       (stops a botnet; the real ceiling)
 *   ip    = this address, any phone        (stops spraying many accounts)
 */
class LoginGuard
{
    /**
     * Count this attempt BEFORE the secret is checked, and say whether it may proceed.
     * Returns 0 if allowed, otherwise the seconds to wait.
     *
     * Counting first matters: if the counter were only read here and written after a failed
     * check, a burst of simultaneous guesses would all read "no failures yet" and all get
     * through. Each hit() is atomic, so only the first N attempts are ever evaluated.
     * A correct PIN clears the count (see succeed()), so legitimate logins leave no trace.
     */
    public function reserve(string $phone, string $ip): int
    {
        $limits = $this->limits($phone, $ip);
        $wait = 0;

        foreach (['pair', 'phone'] as $name) {
            [$key, $max, $decay] = $limits[$name];

            if (RateLimiter::hit($key, $decay) > $max) {
                $wait = max($wait, RateLimiter::availableIn($key));
            }
        }

        // The address counter only counts FAILURES: many customers share one address (mobile
        // carriers put thousands behind a single IP), so their successful logins must not add up.
        [$ipKey, $ipMax] = $limits['ip'];
        if (RateLimiter::tooManyAttempts($ipKey, $ipMax)) {
            $wait = max($wait, RateLimiter::availableIn($ipKey));
        }

        return $wait;
    }

    /** A wrong secret. The phone and pair counters were already counted by reserve(); the address counter is failure-only. */
    public function fail(string $phone, string $ip): void
    {
        [$key, , $decay] = $this->limits($phone, $ip)['ip'];

        RateLimiter::hit($key, $decay);
    }

    /** The person proved who they are: forget this phone's failures (not the address's). */
    public function succeed(string $phone, string $ip): void
    {
        foreach ($this->limits($phone, $ip) as $name => [$key]) {
            if ($name !== 'ip') {
                RateLimiter::clear($key);
            }
        }
    }

    /**
     * Forget a phone's lockouts entirely (after a verified PIN reset by OTP).
     *
     * The counters for "this phone from this address" are keyed by address and we cannot
     * list every address that ever failed, so each phone's counters carry a generation
     * number. Bumping it abandons all of them at once.
     */
    public function reset(string $phone): void
    {
        $key = 'login:generation:' . Phone::key($phone);

        Cache::add($key, 0, now()->addDays(30));
        Cache::increment($key);
    }

    /**
     * Verify a secret for a known user, counting failures.
     *
     * @throws LoginThrottledException
     * @throws InvalidCredentialsException
     */
    public function confirm(User $user, ?string $secret, string $ip): void
    {
        $phone = (string) $user->phone;

        if (($wait = $this->reserve($phone, $ip)) > 0) {
            throw new LoginThrottledException($wait);
        }

        if ($secret === null || $secret === '' || ! Hash::check($secret, (string) $user->password)) {
            $this->fail($phone, $ip);

            throw new InvalidCredentialsException();
        }

        $this->succeed($phone, $ip);
    }

    /** Do the same amount of hashing for an unknown account, so response time does not reveal who is registered. */
    public function burn(string $secret): void
    {
        static $dummy = null;
        $dummy ??= Hash::make(Str::random(24));

        Hash::check($secret, $dummy);
    }

    /** @return array<string,array{0:string,1:int,2:int}> */
    private function limits(string $phone, string $ip): array
    {
        $c = config('security.login');
        $p = Phone::key($phone);
        $g = (int) Cache::get('login:generation:' . $p, 0);

        return [
            'pair'  => ["login:pair:{$p}:{$g}|{$ip}", $c['pair_max'], $c['pair_decay']],
            'phone' => ["login:phone:{$p}:{$g}", $c['phone_max'], $c['phone_decay']],
            'ip'    => ["login:ip:{$ip}", $c['ip_max'], $c['ip_decay']],
        ];
    }
}
