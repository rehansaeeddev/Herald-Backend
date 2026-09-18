<?php

namespace App\Services\WhatsApp;

use App\Models\Shop;
use App\Services\WhatsApp\Exceptions\CountryCodeRequired;
use App\Services\WhatsApp\Exceptions\InvalidPhoneNumber;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Canonicalises a phone number to a WhatsApp id (E.164 digits, no '+'), using
 * the shop's country as the default region. A local number needs a known
 * country; a '+' or '00' number is already international.
 */
class PhoneNumber
{
    public function normalize(Shop $shop, string $input): string
    {
        $trimmed = trim($input);
        $isInternational = str_starts_with($trimmed, '+') || str_starts_with($trimmed, '00');
        $region = $shop->country_code; // ISO alpha-2, or null

        if ($region === null && ! $isInternational) {
            throw new CountryCodeRequired(
                'The shop country is unknown — enter the number in international format (starting with + or 00).',
            );
        }

        // libphonenumber understands '+', not '00'.
        $candidate = str_starts_with($trimmed, '00') ? '+'.substr($trimmed, 2) : $trimmed;

        $util = PhoneNumberUtil::getInstance();

        try {
            $parsed = $util->parse($candidate, $region);
        } catch (NumberParseException $e) {
            throw new InvalidPhoneNumber('Could not parse the phone number.', value: $trimmed, previous: $e);
        }

        if (! $util->isValidNumber($parsed)) {
            throw new InvalidPhoneNumber('That phone number is not valid.', value: $trimmed);
        }

        return ltrim($util->format($parsed, PhoneNumberFormat::E164), '+');
    }
}
