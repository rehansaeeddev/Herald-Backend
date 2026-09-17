<?php

namespace App\Support;

/**
 * Masks a phone number (or any value that may contain one) for storage in
 * import reports and audit metadata, so we never persist a full number outside
 * the contact record itself. Keeps a short prefix and the last 4, e.g.
 * "+923001234567" → "+92•••4567".
 */
class PhoneMask
{
    public static function mask(string $value): string
    {
        $value = trim($value);
        $length = mb_strlen($value);

        if ($length === 0) {
            return '';
        }
        if ($length <= 4) {
            return str_repeat('•', $length);
        }

        $head = mb_substr($value, 0, min(3, $length - 4));

        return $head.'•••'.mb_substr($value, -4);
    }
}
