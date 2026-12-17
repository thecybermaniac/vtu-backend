<?php

namespace App\Services;

use App\Contracts\VendorGateway;
use App\Exceptions\VendorNotSentException;
use App\Models\Purchase;
use App\Support\Money;
use App\Support\VendorOutcome;
use App\Support\Verification;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

/**
 * vtu.ng v1 adapter (api.vtu.ng/v1).
 *
 * How this API behaves, and what we do about it:
 *  - Every purchase returns 201 + `processing`. The final result arrives by
 *    webhook (we then fetch the transaction) or by polling. So a normal purchase
 *    is PENDING first; a customer is told "being processed".
 *  - The Idempotency-Key is permanently bound to its first transaction. We derive
 *    it from our own request_id, so it is stable. If we never learn what happened
 *    (timeout), we look the order up by that key, and if the vendor has no record
 *    we resubmit with the SAME key: it creates the order once or replays it.
 *  - `failed` is followed by an automatic refund to OUR vendor wallet; we refund
 *    the customer's wallet in our own ledger when we see failed/refunded/cancelled.
 *  - Operational errors (our vendor wallet empty, bad key, restricted key) are
 *    never shown to customers; they get a generic message and we log CRITICAL.
 */
class VtuNgV1Gateway implements VendorGateway
{
    /** Our (app-facing) provider names → vtu.ng v1 slugs. */
    private const NETWORKS = ['mtn' => 'mtn', 'glo' => 'glo', 'airtel' => 'airtel', '9mobile' => 't2mobile', 't2mobile' => 't2mobile'];

    private const DISCOS = [
        'ikeja-electric' => 'ikedc', 'eko-electric' => 'ekedc', 'kano-electric' => 'kedco',
        'portharcourt-electric' => 'phed', 'jos-electric' => 'jed', 'ibadan-electric' => 'ibedc',
        'kaduna-electric' => 'kaedco', 'abuja-electric' => 'aedc', 'enugu-electric' => 'eedc',
        'benin-electric' => 'bedc', 'aba-electric' => 'abedc', 'yola-electric' => 'yedc',
    ];

    /** Operational problems: the customer must not see these; we must be told. */
    private const OPERATIONAL_ERRORS = [
        'insufficient_funds', 'authentication_failed', 'invalid_scope', 'environment_mismatch',
        'key_restricted', 'too_many_failed_requests',
    ];

    private const FAILURE_STATES = ['failed', 'refunded', 'cancelled', 'canceled'];

    /** Safe details to show the customer from transaction.metadata. */
    private const DISPLAY_KEYS = [
        'bill_type', 'network', 'phone_number', 'data_plan', 'disco', 'meter_number', 'meter_type',
        'customer_name', 'electricity_units', 'provider', 'smartcard_number', 'account_id',
    ];

    /**
     * What the most recent vendor call looked like, for diagnostics only (the
     * sandbox check prints it). Never contains keys, tokens or request bodies.
     *
     * @var array{path?:string, http?:int, error_code?:?string, error_message?:?string, status?:?string, exception?:?string}
     */
    public array $lastExchange = [];

    public function __construct(private VtuNgV1Client $client) {}

    /** The idempotency key we send: stable per purchase, and a valid UUID. */
    public function vendorKey(Purchase $p): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'easyhub:purchase:' . $p->request_id)->toString();
    }

    public function purchase(Purchase $purchase): VendorOutcome
    {
        try {
            [$path, $payload] = $this->build($purchase);
        } catch (\InvalidArgumentException $e) {
            // Nothing was sent: an unsupported provider can be refunded straight away.
            return VendorOutcome::failed('This provider is not supported right now.');
        }

        return $this->send('POST', $path, [], $payload, $this->vendorKey($purchase), isPurchase: true);
    }

    public function requery(Purchase $purchase): VendorOutcome
    {
        $key = $this->vendorKey($purchase);

        try {
            $res = $purchase->vendor_reference
                ? $this->client->request('GET', '/transactions/' . rawurlencode($purchase->vendor_reference))
                : $this->client->request('GET', '/transactions/' . $key, ['type' => 'bill_payment']);
        } catch (VendorNotSentException|ConnectionException $e) {
            return VendorOutcome::pending('Could not reach the service provider to check this order.');
        } catch (\Throwable $e) {
            Log::error('[vtu-v1] requery error: ' . $e->getMessage());

            return VendorOutcome::pending('We are confirming your order with the service provider.');
        }

        $this->remember('/transactions', $res['status'], $res['body']);

        // No record of this idempotency key: our original request never arrived.
        // Resubmitting with the same key is safe, and only worth doing while the
        // order is still fresh. Past that window a person decides.
        if ($res['status'] === 404 && ! $purchase->vendor_reference) {
            $window = (int) config('vtu.resubmit_window_minutes');

            if ($purchase->submitted_at && $purchase->submitted_at->gte(now()->subMinutes($window))) {
                return $this->purchase($purchase);
            }

            return VendorOutcome::pending('The service provider has no record of this order yet.');
        }

        return $this->classify($res['status'], $res['body'], isPurchase: false);
    }

    public function verify(string $service, string $provider, string $customerId, ?string $variation = null): Verification
    {
        [$path, $payload] = match ($service) {
            'electricity' => ['/bills/electricity/verify-meter', [
                'disco_slug'   => self::DISCOS[strtolower($provider)] ?? strtolower($provider),
                'meter_number' => $customerId,
                'meter_type'   => $variation ?: 'prepaid',
            ]],
            'tv'      => ['/bills/cable-tv/verify-smartcard', ['provider' => strtolower($provider), 'smartcard_number' => $customerId]],
            'betting' => ['/bills/bet-funding/verify-account', ['provider' => strtolower($provider), 'account_id' => $customerId]],
            default   => throw new \InvalidArgumentException("Nothing to verify for {$service}."),
        };

        $res = $this->client->request('POST', $path, json: $payload); // throws if the vendor is unreachable
        $body = $res['body'] ?? [];

        if ($res['status'] >= 500 || $res['body'] === null) {
            throw new \RuntimeException("Verification unavailable (HTTP {$res['status']})");
        }

        $error = $body['error'] ?? null;
        if (is_array($error)) {
            $code = strtolower((string) ($error['code'] ?? ''));
            if (in_array($code, self::OPERATIONAL_ERRORS, true)) {
                Log::critical("[vtu-v1] verify blocked by {$code}: " . ($error['message'] ?? ''));
                throw new \RuntimeException("Verification unavailable ({$code})");
            }

            return new Verification(false, null, $this->clip($error['message'] ?? 'Account verification failed'));
        }

        $details = $body['verification'] ?? $body['validation'] ?? $body['data'] ?? [];
        $details = is_array($details) ? $details : [];

        $name = null;
        foreach (['customer_name', 'name', 'account_name', 'username'] as $key) {
            if (! empty($details[$key]) && is_string($details[$key])) {
                $name = $details[$key];
                break;
            }
        }

        $min = isset($details['minimum_purchase_amount']) && is_numeric($details['minimum_purchase_amount'])
            ? Money::toKobo((string) $details['minimum_purchase_amount'])
            : null;

        return new Verification(
            $res['status'] >= 200 && $res['status'] < 300 && $name !== null,
            $name,
            $this->clip($body['message'] ?? null),
            $min,
            array_intersect_key($details, array_flip(['customer_name', 'name', 'address', 'current_bouquet', 'due_date', 'renewal_amount', 'supports_renewal'])),
        );
    }

    // ── internals ─────────────────────────────────────────────────────────

    /** @return array{0:string,1:array} */
    private function build(Purchase $p): array
    {
        $amount = (float) Money::toNaira((int) $p->amount_kobo);
        $meta = $p->meta ?? [];

        switch ($p->service) {
            case 'airtime':
                return ['/bills/airtime', ['network' => $this->network($p->provider), 'phone' => $p->customer_ref, 'amount' => $amount]];

            case 'data':
                // The price comes from the plan, so no amount is sent.
                return ['/bills/data', ['network' => $this->network($p->provider), 'phone' => $p->customer_ref, 'variation_code' => (string) ($meta['vendor_code'] ?? '')]];

            case 'electricity':
                return ['/bills/electricity', [
                    'disco_slug'   => self::DISCOS[strtolower($p->provider)] ?? throw new \InvalidArgumentException("Unknown DisCo {$p->provider}"),
                    'meter_number' => $p->customer_ref,
                    'meter_type'   => $meta['meter_type'] ?? 'prepaid',
                    'amount'       => $amount,
                ]];

            case 'betting':
                return ['/bills/bet-funding', ['provider' => strtolower($p->provider), 'account_id' => $p->customer_ref, 'amount' => $amount]];

            case 'tv':
                $payload = ['provider' => strtolower($p->provider), 'smartcard_number' => $p->customer_ref];

                if (! empty($meta['vendor_code'])) {
                    // Package change: the plan's own price is charged, so no amount.
                    $payload += ['subscription_type' => 'change', 'variation_code' => (string) $meta['vendor_code']];
                } else {
                    // Plain renewal: a variation code must NOT be sent.
                    $payload += ['subscription_type' => 'renew', 'amount' => $amount];
                }

                return ['/bills/cable-tv', $payload];
        }

        throw new \InvalidArgumentException("Unsupported service {$p->service}");
    }

    private function remember(string $path, ?int $http, ?array $body, ?string $exception = null): void
    {
        $tx = is_array($body['transaction'] ?? null) ? $body['transaction'] : [];
        $status = $tx['status'] ?? null;

        $this->lastExchange = [
            'path'          => $path,
            'http'          => $http,
            'error_code'    => is_array($body['error'] ?? null) ? ($body['error']['code'] ?? null) : null,
            'error_message' => is_array($body['error'] ?? null) ? $this->clip($body['error']['message'] ?? null) : null,
            'status'        => is_array($status) ? ($status['value'] ?? null) : (is_string($status) ? $status : null),
            'exception'     => $exception ? $this->clip($exception) : null,
        ];
    }

    private function network(string $provider): string
    {
        return self::NETWORKS[strtolower($provider)] ?? throw new \InvalidArgumentException("Unknown network {$provider}");
    }

    private function send(string $method, string $path, array $query, array $payload, string $key, bool $isPurchase): VendorOutcome
    {
        try {
            $res = $this->client->request($method, $path, $query, $payload, $key);
            $this->remember($path, $res['status'], $res['body']);
        } catch (VendorNotSentException $e) {
            $this->remember($path, null, null, $e->getMessage());
            Log::critical('[vtu-v1] ' . $e->getMessage());

            return VendorOutcome::failed('This service is temporarily unavailable. Please try again later.');
        } catch (ConnectionException $e) {
            $this->remember($path, null, null, $e->getMessage());

            if ($this->neverReachedVendor($e)) {
                return VendorOutcome::failed('The service provider is unreachable. Please try again.');
            }

            Log::warning("[vtu-v1] {$path} connection problem, outcome unknown: " . $e->getMessage());

            return VendorOutcome::pending('The service provider is slow to respond. We are confirming your order.');
        } catch (\Throwable $e) {
            Log::error("[vtu-v1] {$path} unexpected error: " . $e->getMessage());

            return VendorOutcome::pending('We are confirming your order with the service provider.');
        }

        return $this->classify($res['status'], $res['body'], $isPurchase);
    }

    private function classify(int $http, ?array $body, bool $isPurchase): VendorOutcome
    {
        $error = is_array($body['error'] ?? null) ? $body['error'] : null;

        if ($error !== null) {
            return $this->fromError($http, $error, $isPurchase);
        }

        $tx = is_array($body['transaction'] ?? null) ? $body['transaction'] : null;

        if ($tx !== null && $http >= 200 && $http < 300) {
            $status = $tx['status'] ?? null;
            $state = strtolower((string) (is_array($status) ? ($status['value'] ?? '') : $status));
            $reference = isset($tx['reference']) ? (string) $tx['reference'] : null;
            $message = $this->clip($body['message'] ?? null);
            $meta = is_array($tx['metadata'] ?? null) ? $tx['metadata'] : [];

            if ($state === 'completed') {
                return VendorOutcome::success(
                    $message,
                    $reference,
                    ! empty($meta['electricity_token']) ? (string) $meta['electricity_token'] : null,
                    array_intersect_key($meta, array_flip(self::DISPLAY_KEYS)),
                );
            }

            if (in_array($state, self::FAILURE_STATES, true)) {
                return VendorOutcome::failed($message ?: 'The purchase could not be completed.');
            }

            // processing, or anything we do not recognise: not final.
            return VendorOutcome::pending($message ?: 'Your purchase is being processed.', $reference);
        }

        // No usable body.
        if ($isPurchase && $http >= 400 && $http < 500 && ! in_array($http, [408, 409, 429], true)) {
            return VendorOutcome::failed('The purchase was rejected by the service provider.');
        }

        return VendorOutcome::pending('No clear answer from the service provider yet.');
    }

    private function fromError(int $http, array $error, bool $isPurchase): VendorOutcome
    {
        $code = strtolower((string) ($error['code'] ?? ''));
        $message = $this->clip($error['message'] ?? null);

        if (in_array($code, self::OPERATIONAL_ERRORS, true)) {
            Log::critical("[vtu-v1] OPERATIONAL ERROR {$code} (HTTP {$http}): {$message}. Check the vendor wallet balance, API key, scopes and environment.");

            // Safe to refund a purchase (rejected before processing); a status check just stays unknown.
            return $isPurchase
                ? VendorOutcome::failed('This service is temporarily unavailable. Please try again later.')
                : VendorOutcome::pending('Could not check this order right now.');
        }

        // We cannot tell whether the order was created: keep it, and look it up.
        if (in_array($code, ['idempotency_request_in_progress', 'service_unavailable'], true) || $http >= 500 || $http === 408) {
            return VendorOutcome::pending($message);
        }

        // Rate limits mean the request was not processed. A purchase can be refunded
        // (the customer retries); a status poll just waits.
        if (in_array($code, ['rate_limit_exceeded', 'polling_too_frequent'], true) || $http === 429) {
            return $isPurchase
                ? VendorOutcome::failed('The service is busy. Please try again in a moment.')
                : VendorOutcome::pending();
        }

        if ($isPurchase && $http >= 400 && $http < 500) {
            return VendorOutcome::failed($message ?: 'The purchase was rejected by the service provider.');
        }

        return VendorOutcome::pending($message);
    }

    private function clip(mixed $message): ?string
    {
        return is_string($message) && $message !== '' ? mb_substr($message, 0, 200) : null;
    }

    /** Only "could not resolve host" / "connection refused" prove nothing was sent. */
    private function neverReachedVendor(ConnectionException $e): bool
    {
        $errno = null;
        $previous = $e->getPrevious();
        if ($previous instanceof \GuzzleHttp\Exception\ConnectException) {
            $errno = $previous->getHandlerContext()['errno'] ?? null;
        }

        return in_array($errno, [6, 7], true)
            || (bool) preg_match('/could not resolve host|failed to connect|connection refused/i', $e->getMessage());
    }
}
