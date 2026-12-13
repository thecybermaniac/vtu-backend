<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RespondsWithPurchase;
use App\Models\Purchase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchaseController extends Controller
{
    use RespondsWithPurchase;

    /** GET /purchases/{reference}: status of one of the caller's own purchases. */
    public function show(Request $request, string $reference): JsonResponse
    {
        $purchase = Purchase::query()
            ->where('user_id', $request->user()->id)
            ->where('request_id', $reference)
            ->first();

        if (! $purchase) {
            return response()->json(['success' => false, 'message' => 'Purchase not found.'], 404);
        }

        return $this->purchaseResponse($purchase);
    }
}
