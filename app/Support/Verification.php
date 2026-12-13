<?php

namespace App\Support;

/** The result of checking an account (meter, smartcard, betting id) before taking money. */
final class Verification
{
    /**
     * @param array<string,mixed> $details non-sensitive extras to show the customer (address, bouquet...)
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $name = null,
        public readonly ?string $message = null,
        public readonly ?int $minAmountKobo = null,
        public readonly array $details = [],
    ) {}
}
