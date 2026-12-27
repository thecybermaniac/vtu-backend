<?php

namespace App\Services;

use App\Exceptions\OtpUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Minimal HTTP client for the Infobip API. No business logic, and the key is never put in an error message. */
class InfobipClient
{
    /**
     * @return array{status:int, body:?array}
     *
     * @throws OtpUnavailableException when it is not configured, or Infobip cannot be reached
     */
    public function post(string $path, array $json = [], array $query = []): array
    {
        $base = $this->baseUrl();
        $key = (string) config('services.infobip.api_key');

        if ($base === '' || $key === '') {
            throw new OtpUnavailableException('Infobip is not configured (INFOBIP_BASE_URL, INFOBIP_API_KEY)');
        }

        try {
            $response = Http::withHeaders(['Authorization' => 'App ' . $key])
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(20)
                ->post($base . $path . ($query ? '?' . http_build_query($query) : ''), $json);
        } catch (ConnectionException $e) {
            throw new OtpUnavailableException('Could not reach Infobip: ' . mb_substr($e->getMessage(), 0, 120), 0, $e);
        }

        $body = $response->json();

        return ['status' => $response->status(), 'body' => is_array($body) ? $body : null];
    }

    /** The account URL, tolerant of a missing scheme or a trailing slash. */
    public function baseUrl(): string
    {
        $url = trim((string) config('services.infobip.base_url'));

        if ($url === '') {
            return '';
        }

        return rtrim(preg_match('#^https?://#i', $url) ? $url : 'https://' . $url, '/');
    }
}
