<?php

namespace Tests\Support;

use App\Contracts\VendorGateway;
use App\Models\Purchase;
use App\Support\VendorOutcome;
use App\Support\Verification;

/** A vendor whose answers the test scripts. Records every call it receives. */
class FakeGateway implements VendorGateway
{
    public array $purchaseCalls = [];
    public array $requeryCalls = [];

    /** @param VendorOutcome[] $requeryOutcomes consumed in order; the last one repeats */
    public function __construct(
        public VendorOutcome $purchaseOutcome,
        public array $requeryOutcomes = [],
    ) {}

    public function purchase(Purchase $purchase): VendorOutcome
    {
        $this->purchaseCalls[] = $purchase->request_id;

        return $this->purchaseOutcome;
    }

    public function verify(string $service, string $provider, string $customerId, ?string $variation = null): Verification
    {
        return new Verification(true, 'TEST CUSTOMER');
    }

    public function requery(Purchase $purchase): VendorOutcome
    {
        $this->requeryCalls[] = $purchase->request_id;

        return count($this->requeryOutcomes) > 1
            ? array_shift($this->requeryOutcomes)
            : ($this->requeryOutcomes[0] ?? VendorOutcome::pending());
    }
}
