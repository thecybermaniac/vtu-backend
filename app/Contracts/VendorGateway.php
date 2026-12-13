<?php

namespace App\Contracts;

use App\Models\Purchase;
use App\Support\VendorOutcome;
use App\Support\Verification;

/**
 * The only thing PurchaseService knows about a vendor. Swapping vtu.ng's API
 * version (or vendor) means writing another implementation, not touching the
 * purchase logic.
 */
interface VendorGateway
{
    /** Submit the purchase. Must not throw for vendor/network problems: return PENDING or FAILED. */
    public function purchase(Purchase $purchase): VendorOutcome;

    /** Ask the vendor what happened to a purchase we already submitted. */
    public function requery(Purchase $purchase): VendorOutcome;

    /**
     * Check an account before charging for it (service: electricity | tv | betting).
     * A not-found account is `ok: false`; an unreachable vendor throws.
     *
     * @throws \Throwable when the vendor cannot be reached
     */
    public function verify(string $service, string $provider, string $customerId, ?string $variation = null): Verification;
}
