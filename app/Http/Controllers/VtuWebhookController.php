<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Services\PurchaseService;
use App\Services\VtuNgV1Client;
use App\Support\VendorOutcome;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class VtuWebhookController extends Controller
{
    private const EVENTS = ['transaction.completed', 'transaction.failed', 'transaction.refunded', 'transaction.cancelled'];

    /**
     * POST /api/webhooks/vtu  (public, authenticated by signature only)
     *
     * LIVE: a webhook only says "something changed". After verifying the
     * signature we ask the vendor for its own record of that transaction and act
     * on that (electricity tokens are deliberately left out of webhooks, and a
     * payload is never what we settle money on). A forged, replayed or reordered
     * webhook can therefore do no more than trigger a lookup.
     *
     * SANDBOX: vtu.ng does not persist sandbox transactions, so the lookup always
     * answers 404 and the signed webhook is the ONLY place the simulated outcome
     * appears. No real money moves there, so a correctly signed event is trusted
     * as the outcome. This never applies to the live API.
     */
    public function handle(Request $request, VtuNgV1Client $client, PurchaseService $purchases): JsonResponse
    {
        if (! $client->isValidSignature($request->getContent(), $request->header('X-VTU-Signature-256'))) {
            Log::warning('[vtu:webhook] rejected: invalid or missing signature');

            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $payload = $request->json()->all();
        $event = $request->header('X-VTU-Event') ?: ($payload['event'] ?? null);

        if (! in_array($event, self::EVENTS, true)) {
            return response()->json(['status' => 'ignored']);
        }

        $purchase = $this->findPurchase($payload);

        if (! $purchase) {
            // Not one of ours (or the order's reference is not stored yet; the
            // scheduled reconciliation will find it).
            Log::info("[vtu:webhook] {$event}: no matching purchase");

            return response()->json(['status' => 'ignored']);
        }

        if ($purchase->isFinal()) {
            return response()->json(['status' => 'ok']);
        }

        // vtu.ng wants a 2xx within 10 seconds, so answer now and settle after the response.
        if ($client->isSandbox()) {
            $outcome = $this->simulatedOutcome($event);
            app()->terminating(fn () => $purchases->settle($purchase, $outcome, fromReconcile: true));
        } else {
            app()->terminating(fn () => $purchases->checkNow($purchase));
        }

        return response()->json(['status' => 'ok']);
    }

    /** What a signed sandbox event means. The sandbox has no record we could look up. */
    private function simulatedOutcome(string $event): VendorOutcome
    {
        return $event === 'transaction.completed'
            ? VendorOutcome::success('Sandbox: simulated delivery')
            : VendorOutcome::failed('Sandbox: simulated failure');
    }

    /**
     * The payload layout is not fixed in the public docs, so look in the likely
     * places first and otherwise match ANY string in the payload against the
     * vendor references we hold. Matching is by exact equality with a stored
     * reference, so an unrelated string can never match a purchase.
     */
    private function findPurchase(array $payload): ?Purchase
    {
        foreach (['data.reference', 'data.transaction.reference', 'transaction.reference', 'reference', 'data.transaction_reference'] as $path) {
            $value = data_get($payload, $path);

            if (is_string($value) && $value !== '') {
                $purchase = Purchase::query()->where('vendor_reference', $value)->first();

                if ($purchase) {
                    return $purchase;
                }
            }
        }

        $strings = [];
        $this->collectStrings($payload, $strings);

        return $strings === []
            ? null
            : Purchase::query()->whereIn('vendor_reference', array_values(array_unique($strings)))->orderByDesc('id')->first();
    }

    /** @param array<int,string> $out */
    private function collectStrings(mixed $value, array &$out, int $depth = 0): void
    {
        if ($depth > 6 || count($out) >= 200) {
            return;
        }

        if (is_string($value)) {
            if ($value !== '' && strlen($value) <= 100) {
                $out[] = $value;
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collectStrings($item, $out, $depth + 1);
            }
        }
    }
}
