<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Money helpers. The wallet stores every amount as an integer number of kobo
 * (₦1 = 100 kobo) so balances can never drift through float arithmetic.
 * Naira values only exist at the API boundary, as decimal strings ("1500.50").
 */
final class Money
{
    /**
     * Convert a naira amount (int, float, or numeric string) to integer kobo.
     * Rejects negatives, non-numeric input, and more than two decimal places.
     */
    public static function toKobo(string|int|float $naira): int
    {
        $value = match (true) {
            is_float($naira) => sprintf('%.2F', $naira),
            default          => trim((string) $naira),
        };

        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $m)) {
            throw new InvalidArgumentException("Invalid naira amount: {$value}");
        }

        return ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    /** Format integer kobo as a naira decimal string, e.g. 150050 → "1500.50". */
    public static function toNaira(int $kobo): string
    {
        $sign = $kobo < 0 ? '-' : '';
        $abs  = abs($kobo);

        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    /** Human-readable, e.g. 150050 → "₦1,500.50". */
    public static function format(int $kobo): string
    {
        return '₦' . number_format($kobo / 100, 2);
    }
}
