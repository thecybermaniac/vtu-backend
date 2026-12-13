<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Purchase;
use App\Models\User;
use Illuminate\Http\JsonResponse;

trait RespondsWithPurchase
{
    protected function purchaseResponse(Purchase $p, bool $replayed = false): JsonResponse
    {
        $final = $p->isFinal();
        $ok    = $p->status === Purchase::STATUS_SUCCESS;

        // created / debited / pending / needs_review are all "still working on it" to a customer.
        $status = $final ? $p->status : Purchase::STATUS_PENDING;

        $message = match (true) {
            $ok                                       => $p->vendor_message ?: 'Purchase successful.',
            ! $final                                  => 'Your purchase is being processed. We will notify you as soon as it completes.',
            $p->failure_reason === 'insufficient_balance' => 'Insufficient balance',
            $p->failure_reason === 'abandoned'        => 'The purchase could not be started. Please try again.',
            default                                   => $p->failure_reason ?: 'The purchase could not be completed.',
        };

        $data = [
            'reference'      => $p->request_id,
            'service'        => $p->service,
            'amount'         => $p->amount,
            'transaction_id' => $p->debit_transaction_id,
            'balance'        => User::query()->find($p->user_id)?->balance,
        ] + ($ok ? ($p->vendor_data ?? []) : []);

        if ($ok && $p->token) {
            $data['token'] = $p->token;
        }

        $httpStatus = match (true) {
            $ok                                           => 200,
            ! $final                                      => 202,
            $p->failure_reason === 'insufficient_balance' => 402,
            default                                       => 400,
        };

        $response = response()->json([
            'success' => $status !== Purchase::STATUS_FAILED,
            'status'  => $status,
            'message' => $message,
            'data'    => $data,
        ], $httpStatus);

        if ($replayed) {
            $response->header('Idempotency-Replayed', 'true');
        }

        return $response;
    }
}
