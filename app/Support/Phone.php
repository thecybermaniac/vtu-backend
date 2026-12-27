<?php

namespace App\Support;

/**
 * Nigerian mobile numbers in one canonical form (E.164: +234XXXXXXXXXX).
 *
 * The app and users write the same number several ways (0803…, 234803…,
 * +234 803…). Without one form, the same person can register twice, OTPs go to
 * the wrong string, and a lockout keyed on the phone can be dodged by changing
 * the format.
 */
final class Phone
{
    /** @return string|null +234XXXXXXXXXX, or null if it is not a Nigerian mobile number */
    public static function normalize(?string $input): ?string
    {
        $digits = preg_replace('/[\s().\-]/', '', (string) $input);

        if (preg_match('/^\+?234(\d{10})$/', $digits, $m)) {
            $national = $m[1];
        } elseif (preg_match('/^0(\d{10})$/', $digits, $m)) {
            $national = $m[1];
        } elseif (preg_match('/^(\d{10})$/', $digits, $m)) {
            $national = $m[1];
        } else {
            return null;
        }

        // Mobile numbers start 7, 8 or 9 after the country code.
        return preg_match('/^[789]\d{9}$/', $national) ? '+234' . $national : null;
    }

    /**
     * Every way the same number may already be stored. Existing accounts keep
     * working whichever form they were created with.
     *
     * @return array<int,string>
     */
    public static function variants(string $e164): array
    {
        $national = substr($e164, 4);

        return [$e164, '234' . $national, '0' . $national, $national];
    }

    /** A stable key for rate limits: the canonical number when there is one, else the raw text. */
    public static function key(?string $input): string
    {
        return self::normalize($input) ?? 'raw:' . strtolower(trim((string) $input));
    }
}
