<?php

namespace App\Support;

/**
 * What a vendor told us about one purchase, in vendor-neutral terms.
 *
 * SUCCESS and FAILED are definitive. PENDING means "we do not know yet": a
 * timeout, a 5xx, an unrecognised reply, or an order still in flight. It is
 * never refunded automatically, because the vendor may have delivered.
 */
final class VendorOutcome
{
    public const SUCCESS = 'success';
    public const FAILED  = 'failed';
    public const PENDING = 'pending';

    /**
     * @param array<string,mixed> $data non-sensitive delivery details to show the customer
     */
    private function __construct(
        public readonly string $status,
        public readonly ?string $message = null,
        public readonly ?string $reference = null,
        public readonly ?string $token = null,
        public readonly array $data = [],
    ) {}

    public static function success(?string $message = null, ?string $reference = null, ?string $token = null, array $data = []): self
    {
        return new self(self::SUCCESS, $message, $reference, $token, $data);
    }

    public static function failed(?string $message = null, array $data = []): self
    {
        return new self(self::FAILED, $message, null, null, $data);
    }

    /** @param string|null $reference the vendor's id for the order, when it gave us one */
    public static function pending(?string $message = null, ?string $reference = null): self
    {
        return new self(self::PENDING, $message, $reference);
    }
}
