<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin wrapper over the Paystack API. It never touches the wallet; crediting
 * is DepositService's job and happens only after Paystack's response (or a
 * signed webhook) has been checked against our own deposit record.
 */
class PaystackService
{
    private const BASE_URL = 'https://api.paystack.co';

    private function http(): PendingRequest
    {
        return Http::withToken((string) config('services.paystack.secret'))
            ->acceptJson()
            ->timeout(20);
    }

    /** @return array{authorization_url: string, reference: string} */
    public function initialize(string $email, int $amountKobo, string $reference, array $metadata, ?array $channels = null): array
    {
        $body = [
            'email'        => $email,
            'amount'       => $amountKobo,
            'currency'     => 'NGN',
            'reference'    => $reference,
            'callback_url' => config('services.paystack.callback_url'),
            'metadata'     => $metadata,
        ];

        if ($channels) {
            $body['channels'] = $channels;
        }

        $response = $this->http()->post(self::BASE_URL . '/transaction/initialize', $body);
        $data = $response->json();

        if ($response->failed() || empty($data['status']) || empty($data['data']['authorization_url'])) {
            throw new RuntimeException($data['message'] ?? 'Failed to initialize transaction');
        }

        return $data['data'];
    }

    /** Returns Paystack's `data` object for the transaction. */
    public function verify(string $reference): array
    {
        $response = $this->http()->get(self::BASE_URL . '/transaction/verify/' . rawurlencode($reference));
        $data = $response->json();

        if ($response->failed() || empty($data['status']) || ! isset($data['data'])) {
            throw new RuntimeException($data['message'] ?? 'Transaction verification failed');
        }

        return $data['data'];
    }

    /** Returns Paystack's `data` object (status may be success, failed, or paused). */
    public function chargeAuthorization(string $authorizationCode, string $email, int $amountKobo, string $reference): array
    {
        $response = $this->http()->post(self::BASE_URL . '/transaction/charge_authorization', [
            'authorization_code' => $authorizationCode,
            'email'              => $email,
            'amount'             => $amountKobo,
            'currency'           => 'NGN',
            'reference'          => $reference,
        ]);
        $data = $response->json();

        if (empty($data['data'])) {
            throw new RuntimeException($data['message'] ?? 'Charge failed');
        }

        return $data['data'];
    }

    /** Paystack signs the raw webhook body with HMAC-SHA512 using the secret key. */
    public function isValidSignature(string $rawBody, ?string $signature): bool
    {
        $secret = (string) config('services.paystack.secret');

        if ($secret === '' || $signature === null || $signature === '') {
            return false; // an unset secret must never validate anything
        }

        return hash_equals(hash_hmac('sha512', $rawBody, $secret), $signature);
    }
}
