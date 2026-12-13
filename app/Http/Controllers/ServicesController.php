<?php

namespace App\Http\Controllers;

use App\Exceptions\DailyLimitExceededException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\ServiceUnavailableException;
use App\Http\Controllers\Concerns\RespondsWithPurchase;
use App\Models\Product;
use App\Services\PurchaseService;
use App\Contracts\VendorGateway;
use App\Support\Money;
use App\Support\Verification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Purchases. The client says WHAT it wants; the server decides the price
 * (products table for data/TV packages, configured limits for free-amount
 * services) and PurchaseService does the money handling.
 *
 * Every purchase needs an `Idempotency-Key` header (one UUID per purchase
 * attempt; reuse it only to retry that same attempt).
 */
class ServicesController extends Controller
{
    use RespondsWithPurchase;

    protected const VALID_NETWORKS = ['mtn', 'glo', 'airtel', '9mobile'];

    protected const VALID_BETTING_PLATFORMS = [
        '1xBet', 'BangBet', 'Bet9ja', 'BetKing', 'BetLand', 'BetLion', 'BetWay',
        'CloudBet', 'LiveScoreBet', 'MerryBet', 'NaijaBet', 'NairaBet', 'SportyBet', 'SupaBet',
    ];

    protected const VALID_ELECTRICITY_PROVIDERS = [
        'ikeja-electric', 'eko-electric', 'kano-electric', 'portharcourt-electric',
        'jos-electric', 'ibadan-electric', 'kaduna-electric', 'abuja-electric',
        'enugu-electric', 'benin-electric', 'aba-electric', 'yola-electric',
    ];

    protected const VALID_ELECTRICITY_VARIATIONS = ['prepaid', 'postpaid'];

    protected const VALID_TV_PLATFORMS = ['dstv', 'gotv', 'startimes'];

    public function __construct(
        protected VendorGateway $vendor,
        protected PurchaseService $purchases,
    ) {}

    /** POST /services/airtime */
    public function airtime(Request $request): JsonResponse
    {
        $limits = config('vtu.amount_limits_kobo.airtime');

        $validator = Validator::make($request->all(), [
            'phone'      => 'required|string',
            'amount'     => 'required|numeric|min:0|decimal:0,2',
            'network_id' => ['required', 'string', Rule::in(self::VALID_NETWORKS)],
        ], ['network_id.in' => 'network_id must be one of: ' . implode(', ', self::VALID_NETWORKS)]);

        if ($fail = $this->firstError($validator)) {
            return $fail;
        }

        $amountKobo = Money::toKobo($request->input('amount'));
        if ($fail = $this->amountOutOfRange($amountKobo, $limits)) {
            return $fail;
        }

        $network = strtolower($request->input('network_id'));
        $phone   = $request->input('phone');

        return $this->place($request, [
            'service'      => 'airtime',
            'provider'     => $network,
            'customer_ref' => $phone,
            'amount_kobo'  => $amountKobo,
            'description'  => "Airtime purchase - {$phone}",
            'service_name' => strtoupper($network) . ' Airtime',
        ]);
    }

    /** POST /services/data  (the price comes from the catalog, never the request) */
    public function data(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone'        => 'required|string',
            'variation_id' => 'required',
            'network_id'   => ['required', 'string', Rule::in(self::VALID_NETWORKS)],
        ], ['network_id.in' => 'network_id must be one of: ' . implode(', ', self::VALID_NETWORKS)]);

        if ($fail = $this->firstError($validator)) {
            return $fail;
        }

        $network = strtolower($request->input('network_id'));
        $product = $this->findProduct('data', $network, (string) $request->input('variation_id'));

        if (! $product) {
            return $this->fail('This data plan is not available.', 422);
        }

        $phone = $request->input('phone');

        return $this->place($request, [
            'service'      => 'data',
            'provider'     => $network,
            'customer_ref' => $phone,
            'amount_kobo'  => (int) $product->price_kobo,
            'product_id'   => $product->id,
            'meta'         => ['vendor_code' => $product->vendor_code, 'plan_name' => $product->name],
            'description'  => "Data purchase - {$phone} ({$product->name})",
            'service_name' => strtoupper($network) . " Data ({$product->name})",
        ]);
    }

    /** POST /services/betting */
    public function betting(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|string',
            'service_id'  => ['required', 'string', Rule::in(self::VALID_BETTING_PLATFORMS)],
            'amount'      => 'required|numeric|min:0|decimal:0,2',
        ], ['service_id.in' => 'service_id must be one of: ' . implode(', ', self::VALID_BETTING_PLATFORMS)]);

        if ($fail = $this->firstError($validator)) {
            return $fail;
        }

        $amountKobo = Money::toKobo($request->input('amount'));
        if ($fail = $this->amountOutOfRange($amountKobo, config('vtu.amount_limits_kobo.betting'))) {
            return $fail;
        }

        $customerId = $request->input('customer_id');
        $serviceId  = $request->input('service_id');

        // Verify BEFORE charging anything.
        $verified = $this->verifyOrFail('betting', $customerId, $serviceId, null, "Could not verify customer's account ID");
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        return $this->place($request, [
            'service'      => 'betting',
            'provider'     => $serviceId,
            'customer_ref' => $customerId,
            'amount_kobo'  => $amountKobo,
            'description'  => "Betting funding - {$serviceId} ({$customerId})",
            'service_name' => $serviceId . ' Betting',
        ]);
    }

    /** POST /services/electricity */
    public function electricity(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id'  => 'required|string',
            'service_id'   => ['required', 'string', Rule::in(self::VALID_ELECTRICITY_PROVIDERS)],
            'variation_id' => ['required', 'string', Rule::in(self::VALID_ELECTRICITY_VARIATIONS)],
            'amount'       => 'required|numeric|min:0|decimal:0,2',
        ], [
            'service_id.in'   => 'service_id must be one of: ' . implode(', ', self::VALID_ELECTRICITY_PROVIDERS),
            'variation_id.in' => 'variation_id must be either: prepaid or postpaid',
        ]);

        if ($fail = $this->firstError($validator)) {
            return $fail;
        }

        $amountKobo = Money::toKobo($request->input('amount'));
        if ($fail = $this->amountOutOfRange($amountKobo, config('vtu.amount_limits_kobo.electricity'))) {
            return $fail;
        }

        $customerId = $request->input('customer_id');
        $serviceId  = $request->input('service_id');
        $meterType  = $request->input('variation_id');

        $verified = $this->verifyOrFail('electricity', $customerId, $serviceId, $meterType, 'Could not verify meter/account number');
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        // The DisCo can require more than our own minimum.
        if ($verified->minAmountKobo !== null && $amountKobo < $verified->minAmountKobo) {
            return $this->fail('The minimum purchase for this meter is ' . Money::format($verified->minAmountKobo) . '.', 400);
        }

        return $this->place($request, [
            'service'      => 'electricity',
            'provider'     => $serviceId,
            'customer_ref' => $customerId,
            'amount_kobo'  => $amountKobo,
            'meta'         => ['meter_type' => $meterType],
            'description'  => "Electricity purchase - {$serviceId} ({$customerId})",
            'service_name' => ucwords(str_replace('-', ' ', $serviceId)),
        ]);
    }

    /**
     * POST /services/tv
     * A package change/subscription is priced from the catalog (send variation_id).
     * A plain renewal has no package, so it takes an amount within the limits.
     */
    public function tv(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id'       => 'required|string',
            'service_id'        => ['required', 'string', Rule::in(self::VALID_TV_PLATFORMS)],
            'subscription_type' => 'nullable|string',
            'variation_id'      => 'nullable|string',
            'amount'            => 'nullable|numeric|min:0|decimal:0,2',
        ], ['service_id.in' => 'service_id must be one of: ' . implode(', ', self::VALID_TV_PLATFORMS)]);

        if ($fail = $this->firstError($validator)) {
            return $fail;
        }

        $customerId = $request->input('customer_id');
        $serviceId  = strtolower($request->input('service_id'));
        $meta       = ['subscription_type' => $request->input('subscription_type')];
        $productId  = null;

        if ($request->filled('variation_id')) {
            $product = $this->findProduct('tv', $serviceId, (string) $request->input('variation_id'));

            if (! $product) {
                return $this->fail('This TV package is not available.', 422);
            }

            $amountKobo = (int) $product->price_kobo;
            $productId  = $product->id;
            $meta      += ['vendor_code' => $product->vendor_code, 'plan_name' => $product->name];
        } else {
            if (! $request->filled('amount')) {
                return $this->fail('Choose a package, or enter the renewal amount.', 422);
            }

            $amountKobo = Money::toKobo($request->input('amount'));
            if ($fail = $this->amountOutOfRange($amountKobo, config('vtu.amount_limits_kobo.tv'))) {
                return $fail;
            }
        }

        $verified = $this->verifyOrFail('tv', $customerId, $serviceId, null, "Could not verify customer's account ID");
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        return $this->place($request, [
            'service'      => 'tv',
            'provider'     => $serviceId,
            'customer_ref' => $customerId,
            'amount_kobo'  => $amountKobo,
            'product_id'   => $productId,
            'meta'         => $meta,
            'description'  => "TV subscription - {$serviceId} ({$customerId})",
            'service_name' => strtoupper($serviceId),
        ]);
    }

    /** POST /services/verify-customer */
    public function verifyCustomer(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id'  => 'required|string',
            'service_id'   => 'required|string',
            'variation_id' => 'nullable|string',
        ]);

        if ($fail = $this->firstError($validator)) {
            return $fail;
        }

        $provider = $request->input('service_id');
        $service = $this->serviceFor($provider);

        if (! $service) {
            return $this->fail('This provider cannot be verified.', 422);
        }

        $verified = $this->verifyOrFail($service, $request->input('customer_id'), $provider, $request->input('variation_id'), 'Could not verify customer account');
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        return response()->json([
            'success' => true,
            'message' => $verified->message,
            'data'    => ['name' => $verified->name, 'customer_name' => $verified->name]
                + $verified->details
                + ($verified->minAmountKobo !== null ? ['minimum_amount' => Money::toNaira($verified->minAmountKobo)] : []),
        ]);
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /** Common tail of every purchase endpoint. */
    protected function place(Request $request, array $order): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');

        if (! preg_match('/^[A-Za-z0-9._-]{8,100}$/', $key)) {
            return response()->json([
                'success' => false,
                'code'    => 'idempotency_key_required',
                'message' => 'An Idempotency-Key header (a unique value per purchase, 8-100 characters) is required.',
            ], 400);
        }

        try {
            [$purchase, $replayed] = $this->purchases->place($request->user(), $key, $order);
        } catch (ServiceUnavailableException $e) {
            return $this->fail($e->getMessage(), 503);
        } catch (DailyLimitExceededException $e) {
            return $this->fail($e->getMessage(), 422);
        } catch (IdempotencyConflictException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        return $this->purchaseResponse($purchase, $replayed);
    }

    protected function findProduct(string $service, string $provider, string $vendorCode): ?Product
    {
        $product = Product::query()
            ->where('source', config('services.vtu.driver') === 'v2' ? 'v2' : 'v1') // a code only works on its own API
            ->where('service', $service)
            ->where('provider', $provider)
            ->where('vendor_code', $vendorCode)
            ->where('active', true)
            ->first();

        // Never sell below what the vendor charges us.
        if ($product && $product->cost_kobo !== null && $product->price_kobo < $product->cost_kobo) {
            Log::warning("[catalog] product {$product->id} priced below cost ({$product->price_kobo} < {$product->cost_kobo}); refusing to sell");

            return null;
        }

        return $product;
    }

    protected function amountOutOfRange(int $amountKobo, array $limits): ?JsonResponse
    {
        if ($amountKobo < $limits['min'] || $amountKobo > $limits['max']) {
            return $this->fail('Amount must be between ' . Money::format($limits['min']) . ' and ' . Money::format($limits['max']) . '.', 400);
        }

        return null;
    }

    /** Pre-debit account check. Returns an error response, or the Verification when the account is valid. */
    protected function verifyOrFail(string $service, string $customerId, string $provider, ?string $variation, string $errorMessage): JsonResponse|Verification
    {
        try {
            $result = $this->vendor->verify($service, $provider, $customerId, $variation);
        } catch (\Throwable $e) {
            Log::error("[{$service}] verification error: " . $e->getMessage());

            return $this->fail($errorMessage, 502);
        }

        if (! $result->ok) {
            return $this->fail($result->message ?: 'Account verification failed', 400);
        }

        return $result;
    }

    /** Which kind of account a provider id refers to (for the stand-alone verify endpoint). */
    protected function serviceFor(string $provider): ?string
    {
        $p = strtolower($provider);

        return match (true) {
            in_array($p, self::VALID_ELECTRICITY_PROVIDERS, true) => 'electricity',
            in_array($p, self::VALID_TV_PLATFORMS, true)          => 'tv',
            in_array($p, array_map('strtolower', self::VALID_BETTING_PLATFORMS), true) => 'betting',
            default => null,
        };
    }

    protected function firstError($validator): ?JsonResponse
    {
        return $validator->fails() ? $this->fail($validator->errors()->first(), 400) : null;
    }

    protected function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
