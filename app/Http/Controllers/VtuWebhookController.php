<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Services\PurchaseService;
use App\Services\VtuNgV1Client;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class VtuWebhookController extends Controller
{
    private const EVENTS = ['transaction.completed', 'transaction.failed', 'transaction.refunded', 'transaction.cancelled'];

    /**
     * POST /api/webhooks/vtu  (public, authenticated by signature only)
     *
     * A webhook only says "something changed". Delivery details such as
     * electricity tokens are deliberately left out of webhooks by vtu.ng, and a
     * payload is never what we settle money on. So after verifying the
     * signature we ask the vendor for its own record of that transaction, and
     * act on that. A forged, replayed or reordered webhook can therefore do no
     * more than trigger a lookup.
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

        $reference = $this->reference($payload);
        $purchase = $reference ? Purchase::query()->where('vendor_reference', $reference)->first() : null;

        if (! $purchase) {
            // Not one of ours (or the order's reference is not stored yet; the
            // scheduled reconciliation will find it).
            Log::info('[vtu:webhook] no matching purchase for reference ' . ($reference ?? 'null'));

            return response()->json(['status' => 'ignored']);
        }

        if (! $purchase->isFinal()) {
            // vtu.ng wants a 2xx within 10 seconds, so answer now and do the lookup after the response.
            app()->terminating(fn () => $purchases->checkNow($purchase));
        }

        return response()->json(['status' => 'ok']);
    }

    /** The payload layout is not fixed in the public docs, so look in the likely places. */
    private function reference(array $payload): ?string
    {
        foreach (['data.reference', 'data.transaction.reference', 'transaction.reference', 'reference', 'data.transaction_reference'] as $path) {
            $value = data_get($payload, $path);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
