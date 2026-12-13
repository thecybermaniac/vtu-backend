<?php

namespace App\Services;

use App\Exceptions\VendorNotSentException;
use Illuminate\Support\Facades\Http;

/**
 * Low-level HTTP client for the vtu.ng v1 API (https://api.vtu.ng/v1,
 * sandbox: https://sandbox.vtu.ng/v1). No business logic lives here.
 */
class VtuNgV1Client
{
    public function baseUrl(): string
    {
        return rtrim((string) config('services.vtu.base_url'), '/');
    }

    /** Sandbox keys (vtu_sk_test_) only work on the sandbox host, and never move real money. */
    public function isSandbox(): bool
    {
        return str_contains($this->baseUrl(), 'sandbox');
    }

    /**
     * @return array{status:int, body:?array, replayed:bool}
     *
     * @throws VendorNotSentException when no API key is configured (nothing was sent)
     * @throws \Illuminate\Http\Client\ConnectionException when the outcome of the call is unknown
     */
    public function request(string $method, string $path, array $query = [], ?array $json = null, ?string $idempotencyKey = null): array
    {
        $key = (string) config('services.vtu.api_key');

        if ($key === '') {
            throw new VendorNotSentException('VTU_API_KEY is not configured');
        }

        $request = Http::withToken($key)->acceptJson()->connectTimeout(10)->timeout(30);

        if ($idempotencyKey !== null) {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        $url = $this->baseUrl() . $path;

        $response = strtoupper($method) === 'GET'
            ? $request->get($url, $query)
            : $request->post($url, $json ?? []);

        $body = $response->json();

        return [
            'status'   => $response->status(),
            'body'     => is_array($body) ? $body : null,
            'replayed' => strtolower((string) $response->header('Idempotency-Replayed')) === 'true',
        ];
    }

    /** X-VTU-Signature-256 is the HMAC-SHA256 of the raw request body. */
    public function isValidSignature(string $rawBody, ?string $header): bool
    {
        $secret = (string) config('services.vtu.webhook_secret');

        if ($secret === '' || $header === null || trim($header) === '') {
            return false; // an unset secret must never validate anything
        }

        $given = strtolower(trim($header));
        $given = str_starts_with($given, 'sha256=') ? substr($given, 7) : $given;

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $given);
    }
}
