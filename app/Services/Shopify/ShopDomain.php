<?php

namespace App\Services\Shopify;

final class ShopDomain
{
    private const PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9\-_]*\.myshopify\.com$/';

    /**
     * Returns the lowercase shop domain ("example.myshopify.com") or null when
     * the value isn't a valid myshopify domain. Anything that ends up in a URL
     * or a response header must go through this first.
     */
    public static function sanitize(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $domain = strtolower(trim($value));
        $domain = preg_replace('#^https?://#', '', $domain);
        $domain = rtrim($domain, '/');

        return preg_match(self::PATTERN, $domain) === 1 ? $domain : null;
    }
}
