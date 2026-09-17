<?php

namespace App\Support;

/**
 * Converts a Shopify money string (e.g. "39.90") to an integer in the currency's
 * minor units, parsing the STRING digit-by-digit — never via float, so there are
 * no rounding surprises. Accounts for 0-decimal (JPY) and 3-decimal (KWD)
 * currencies; everything else is 2 decimals.
 */
class Money
{
    /** ISO-4217 currencies with no minor unit. */
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /** ISO-4217 currencies with three minor-unit digits. */
    private const THREE_DECIMAL = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    public static function toMinorUnits(?string $amount, ?string $currency): int
    {
        $amount = trim((string) $amount);
        if ($amount === '') {
            return 0;
        }

        $decimals = self::decimals($currency);

        $negative = str_starts_with($amount, '-');
        $amount = ltrim($amount, '+-');

        // Digits, optionally a single decimal point. Anything else → 0 (like NaN).
        if (! preg_match('/^(\d*)(?:\.(\d*))?$/', $amount, $m)) {
            return 0;
        }

        $integer = $m[1] === '' ? '0' : $m[1];
        // Pad or truncate the fraction to the currency's precision (no rounding —
        // Shopify already sends the amount at the correct precision).
        $fraction = substr(str_pad($m[2] ?? '', $decimals, '0'), 0, $decimals);

        $value = (int) ($integer.$fraction);

        return $negative ? -$value : $value;
    }

    public static function decimals(?string $currency): int
    {
        $code = strtoupper(trim((string) $currency));

        return match (true) {
            in_array($code, self::ZERO_DECIMAL, true) => 0,
            in_array($code, self::THREE_DECIMAL, true) => 3,
            default => 2,
        };
    }
}
