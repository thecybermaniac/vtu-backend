<?php

namespace App\Services;

use App\Exceptions\VendorNotSentException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class VtuNgService
{
    protected const BASE_URL = 'https://vtu.ng/wp-json';
    protected const JWT_CACHE_KEY = 'vtu_ng_jwt';
    protected const JWT_CACHE_TTL = 2700; // 45 minutes, in seconds

    /**
     * Get a cached JWT, or fetch + cache a fresh one if none exists.
     */
    public function getJwt(): string
    {
        return Cache::remember(self::JWT_CACHE_KEY, self::JWT_CACHE_TTL, function () {
            return $this->fetchFreshJwt();
        });
    }

    /**
     * Force-fetch a new JWT from vtu.ng and overwrite the cache.
     */
    protected function fetchFreshJwt(): string
    {
        $response = Http::post(self::BASE_URL . '/jwt-auth/v1/token', [
            'username' => config('services.vtu.username'),
            'password' => config('services.vtu.password'),
        ]);

        $data = $response->json();

        if (!$response->successful() || empty($data['token'])) {
            throw new \Exception($data['message'] ?? 'Failed to obtain VTU JWT token');
        }

        return $data['token'];
    }

    /**
     * Drop the cached JWT (e.g. after a 401/expired-token response from vtu.ng).
     */
    public function forgetJwt(): void
    {
        Cache::forget(self::JWT_CACHE_KEY);
    }

    /**
     * Run a vtu.ng call with the cached JWT. If it fails due to an
     * auth/expired-token error, forget the cached token, fetch a fresh
     * one, and retry exactly once.
     */
    protected function withJwtRetry(callable $callback): array
    {
        $jwt = $this->getJwt();

        $result = $callback($jwt);

        if ($this->isAuthError($result)) {
            $this->forgetJwt();
            $jwt = $this->getJwt();
            $result = $callback($jwt);
        }

        return $result;
    }

    protected function isAuthError(array $result): bool
    {
        $code = $result['code'] ?? null;
        $message = strtolower($result['message'] ?? '');

        return in_array($code, ['jwt_auth_invalid_token', 'jwt_auth_bad_config', 'invalid_token'], true)
            || str_contains($message, 'expired')
            || str_contains($message, 'invalid token')
            || str_contains($message, 'unauthorized');
    }

    public function verifyCustomer(string $jwt, string $customerId, string $serviceId, ?string $variationId = null): array
    {
        $payload = [
            'customer_id' => $customerId,
            'service_id' => $serviceId,
        ];

        if ($variationId !== null) {
            $payload['variation_id'] = $variationId;
        }

        $response = Http::withToken($jwt)
            ->post(self::BASE_URL . '/api/v2/verify-customer', $payload);

        if (!$response->successful()) {
            throw new \Exception('Failed to verify customer account');
        }

        return $response->json();
    }

    /**
     * POST to a vtu.ng v2 endpoint with the cached JWT and explicit timeouts.
     *
     * Returns ['status' => HTTP status, 'body' => decoded JSON or null].
     * Throws VendorNotSentException if we could not even obtain a token (nothing
     * was sent). A ConnectionException is allowed to bubble up: whether the
     * vendor received the request is then unknown, and the caller must say so.
     * One retry with a fresh token if the vendor rejects the JWT (nothing was
     * processed in that case).
     *
     * @return array{status:int, body:?array}
     */
    public function request(string $path, array $payload): array
    {
        $send = function () use ($path, $payload): array {
            try {
                $jwt = $this->getJwt();
            } catch (\Throwable $e) {
                throw new VendorNotSentException('Could not authenticate with the service provider', 0, $e);
            }

            $response = Http::withToken($jwt)
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(30)
                ->post(self::BASE_URL . $path, $payload);

            $body = $response->json();

            return ['status' => $response->status(), 'body' => is_array($body) ? $body : null];
        };

        $result = $send();

        if (in_array($result['status'], [401, 403], true) || $this->isAuthError($result['body'] ?? [])) {
            $this->forgetJwt();
            $result = $send();
        }

        return $result;
    }
}
