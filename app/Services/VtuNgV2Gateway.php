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

/**
 * vtu.ng "wp-json/api/v2" adapter.
 *
 * Classification is deliberately conservative. Only an explicit success or an
 * explicit rejection settles an order; a timeout, 5xx, empty body or any reply
 * we do not recognise is PENDING and gets requeried. We would rather hold a
 * purchase for a while than refund one the vendor has already delivered.
 */
class VtuNgV2Gateway implements VendorGateway
{
    private const FAILURE_CODES = ['failure', 'failed', 'error', 'insufficient_funds', 'validation_failed'];
    private const FAILURE_STATES = ['failed', 'failure', 'refunded', 'cancelled', 'canceled', 'reversed'];
    private const SUCCESS_STATES = ['completed', 'success', 'successful', 'delivered'];
    private const PENDING_STATES = ['processing', 'pending', 'queued', 'initiated', 'in_progress'];

    /** Safe, non-sensitive delivery details we may show the customer. */
    private const DISPLAY_KEYS = ['network', 'phone', 'amount', 'order_id', 'service_name', 'customer_id', 'customer_name', 'amount_charged', 'units', 'plan'];

    public function __construct(private VtuNgService $vtu) {}

    public function purchase(Purchase $purchase): VendorOutcome
    {
        [$path, $payload] = $this->build($purchase);

        return $this->send($path, $payload, isRequery: false);
    }

    public function requery(Purchase $purchase): VendorOutcome
    {
        return $this->send('/api/v2/requery', ['request_id' => $purchase->request_id], isRequery: true);
    }

    public function verify(string $service, string $provider, string $customerId, ?string $variation = null): Verification
    {
        $jwt = $this->vtu->getJwt();
        $result = $this->vtu->verifyCustomer($jwt, $customerId, $provider, $variation);

        $ok = ($result['success'] ?? false) === true || ($result['code'] ?? null) === 'success';
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        $name = $data['name'] ?? $data['customer_name'] ?? null;

        return new Verification(
            $ok,
            $name ? (string) $name : null,
            isset($result['message']) ? (string) $result['message'] : null,
            null,
            array_intersect_key($data, array_flip(['name', 'customer_name', 'address', 'customer_id'])),
        );
    }

    // ── internals ─────────────────────────────────────────────────────────

    /** @return array{0:string,1:array} */
    private function build(Purchase $p): array
    {
        $amount = (float) Money::toNaira((int) $p->amount_kobo);
        $meta = $p->meta ?? [];

        return match ($p->service) {
            'airtime' => ['/api/v2/airtime', [
                'request_id' => $p->request_id,
                'phone'      => $p->customer_ref,
                'service_id' => strtolower($p->provider),
                'amount'     => $amount,
            ]],
            'data' => ['/api/v2/data', [
                'request_id'   => $p->request_id,
                'phone'        => $p->customer_ref,
                'service_id'   => strtolower($p->provider),
                'variation_id' => (int) ($meta['vendor_code'] ?? 0),
            ]],
            'betting' => ['/api/v2/betting', [
                'request_id'  => $p->request_id,
                'customer_id' => $p->customer_ref,
                'service_id'  => $p->provider,
                'amount'      => $amount,
            ]],
            'electricity' => ['/api/v2/electricity', [
                'request_id'   => $p->request_id,
                'customer_id'  => $p->customer_ref,
                'service_id'   => $p->provider,
                'variation_id' => $meta['meter_type'] ?? null,
                'amount'       => $amount,
            ]],
            'tv' => ['/api/v2/tv', [
                'request_id'        => $p->request_id,
                'customer_id'       => $p->customer_ref,
                'service_id'        => $p->provider,
                'variation_id'      => $meta['vendor_code'] ?? null,
                'subscription_type' => $meta['subscription_type'] ?? null,
                'amount'            => $amount,
            ]],
        };
    }

    private function send(string $path, array $payload, bool $isRequery): VendorOutcome
    {
        try {
            $res = $this->vtu->request($path, $payload);
        } catch (VendorNotSentException $e) {
            // We never reached the vendor. For a purchase that is a definite failure.
            return $isRequery
                ? VendorOutcome::pending('Could not reach the service provider to check this order.')
                : VendorOutcome::failed('Could not authenticate with the service provider. Please try again.');
        } catch (ConnectionException $e) {
            if (! $isRequery && $this->neverReachedVendor($e)) {
                return VendorOutcome::failed('The service provider is unreachable. Please try again.');
            }

            Log::warning("[vendor] {$path} connection problem, outcome unknown: " . $e->getMessage());

            return VendorOutcome::pending('The service provider is slow to respond. We are confirming your order.');
        } catch (\Throwable $e) {
            Log::error("[vendor] {$path} unexpected error: " . $e->getMessage());

            return VendorOutcome::pending('We are confirming your order with the service provider.');
        }

        return $this->classify($res['status'], $res['body'], $isRequery);
    }

    private function classify(int $http, ?array $body, bool $isRequery): VendorOutcome
    {
        if ($body === null) {
            return VendorOutcome::pending('No clear answer from the service provider yet.');
        }

        $code    = strtolower((string) ($body['code'] ?? ''));
        $message = isset($body['message']) ? mb_substr((string) $body['message'], 0, 200) : null;
        $data    = is_array($body['data'] ?? null) ? $body['data'] : [];
        $state   = strtolower((string) ($data['status'] ?? $data['order_status'] ?? ''));

        // Explicit failure signals always win.
        if (in_array($code, self::FAILURE_CODES, true) || in_array($state, self::FAILURE_STATES, true)) {
            return VendorOutcome::failed($message ?: 'The purchase could not be completed.');
        }

        if ($code === 'success') {
            if (in_array($state, self::PENDING_STATES, true)) {
                return VendorOutcome::pending($message);
            }

            // A requery reply that says "success" only tells us the lookup worked.
            // Settle only if it also names a success state for the order itself.
            if ($isRequery && ! in_array($state, self::SUCCESS_STATES, true)) {
                return VendorOutcome::pending($message);
            }

            return VendorOutcome::success(
                $message,
                isset($data['order_id']) ? (string) $data['order_id'] : null,
                $this->extractToken($data),
                array_intersect_key($data, array_flip(self::DISPLAY_KEYS)),
            );
        }

        // A purchase the vendor rejected outright (validation, auth, balance...)
        // was not processed. 408/409 are ambiguous (timeout / duplicate id).
        if (! $isRequery && $http >= 400 && $http < 500 && ! in_array($http, [408, 409], true)) {
            return VendorOutcome::failed($message ?: 'The purchase was rejected by the service provider.');
        }

        return VendorOutcome::pending($message);
    }

    private function extractToken(array $data): ?string
    {
        foreach (['token', 'electricity_token', 'purchased_code'] as $key) {
            if (! empty($data[$key]) && is_scalar($data[$key])) {
                return (string) $data[$key];
            }
        }

        return null;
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
