<?php

namespace App\Support;

/**
 * Refuses the numeric PINs people (and attackers) try first. The real defence is
 * throttling and lockout; this just removes the first guesses from the table.
 */
final class WeakSecret
{
    private const COMMON = ['123456', '654321', '112233', '121212', '123123', '000123', '101010', '111222', '159753', '789456', '123321', '696969', '102030', '112211', '1234', '4321', '1122', '2580', '1212', '1004', '2000', '2001'];

    public static function isWeak(string $digits): bool
    {
        if (! ctype_digit($digits) || $digits === '') {
            return true;
        }

        $n = strlen($digits);

        // 000000, 7777
        if (count(array_unique(str_split($digits))) === 1) {
            return true;
        }

        // 123456, 234567, 654321, 8765
        $asc = $desc = true;
        for ($i = 1; $i < $n; $i++) {
            $asc = $asc && ((int) $digits[$i] === ((int) $digits[$i - 1] + 1) % 10);
            $desc = $desc && ((int) $digits[$i] === ((int) $digits[$i - 1] + 9) % 10);
        }
        if ($asc || $desc) {
            return true;
        }

        // 121212, 123123, 1212, 565656
        foreach ([2, 3] as $block) {
            if ($n % $block === 0 && $n > $block && str_repeat(substr($digits, 0, $block), intdiv($n, $block)) === $digits) {
                return true;
            }
        }

        return in_array($digits, self::COMMON, true);
    }
}
