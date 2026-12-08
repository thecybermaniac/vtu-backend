<?php

namespace App\Http\Controllers;

use App\Models\Deposit;
use App\Services\DepositService;
use App\Services\PaystackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaystackWebhookController extends Controller
{
    /**
     * POST /api/webhooks/paystack  (public, authenticated by signature only)
     */
    public function handle(Request $request, PaystackService $paystack, DepositService $deposits): JsonResponse
    {
        // The signature covers the exact raw bytes, so verify before decoding.
        if (! $paystack->isValidSignature($request->getContent(), $request->header('x-paystack-signature'))) {
            Log::warning('[paystack:webhook] rejected: invalid signature');

            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $event = $request->json()->all();

        if (($event['event'] ?? null) !== 'charge.success') {
            return response()->json(['status' => 'ignored']);
        }

        $tx = $event['data'] ?? [];
        $deposit = Deposit::query()->where('reference', $tx['reference'] ?? '')->first();

        if (! $deposit) {
            // Not one of ours (e.g. another integration on the same account).
            Log::warning('[paystack:webhook] charge.success for unknown reference ' . ($tx['reference'] ?? 'null'));

            return response()->json(['status' => 'ignored']);
        }

        // A thrown error becomes a 500, so Paystack retries the delivery.
        $deposits->settle($deposit, $tx);

        return response()->json(['status' => 'ok']);
    }
}
