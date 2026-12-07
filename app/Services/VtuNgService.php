<?php

namespace App\Services;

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

    public function purchaseAirtime(string $jwt, string $phone, string $networkId, float $amount): array
    {
        $response = Http::withToken($jwt)->post(self::BASE_URL . '/api/v2/airtime', [
            'request_id' => 'utill_' . random_int(0, 999999),
            'phone' => $phone,
            'service_id' => strtolower($networkId),
            'amount' => $amount,
        ]);

        return $response->json();
    }

    public function purchaseData(string $jwt, string $phone, string $networkId, int $variationId): array
    {
        $response = Http::withToken($jwt)->post(self::BASE_URL . '/api/v2/data', [
            'request_id' => 'utill_data_' . random_int(0, 999999),
            'phone' => $phone,
            'service_id' => strtolower($networkId),
            'variation_id' => $variationId,
        ]);

        return $response->json();
    }

    public function fundBettingAccount(string $jwt, string $customerId, string $serviceId, float $amount): array
    {
        $response = Http::withToken($jwt)->post(self::BASE_URL . '/api/v2/betting', [
            'request_id' => 'utill_betting_' . random_int(0, 999999),
            'customer_id' => $customerId,
            'service_id' => $serviceId,
            'amount' => $amount,
        ]);

        return $response->json();
    }

    public function purchaseElectricity(string $jwt, string $customerId, string $serviceId, string $variationId, float $amount): array
    {
        $response = Http::withToken($jwt)->post(self::BASE_URL . '/api/v2/electricity', [
            'request_id' => 'utill_elec_' . now()->timestamp . '_' . random_int(0, 999999),
            'customer_id' => $customerId,
            'service_id' => $serviceId,
            'variation_id' => $variationId,
            'amount' => $amount,
        ]);

        return $response->json();
    }

    public function purchaseTvSubscription(string $jwt, string $customerId, string $serviceId, ?string $variationId, ?string $subscriptionType, float $amount): array
    {
        $response = Http::withToken($jwt)->post(self::BASE_URL . '/api/v2/tv', [
            'request_id' => 'utill_tv_' . random_int(0, 999999),
            'customer_id' => $customerId,
            'service_id' => $serviceId,
            'variation_id' => $variationId,
            'subscription_type' => $subscriptionType,
            'amount' => $amount,
        ]);

        return $response->json();
    }
}