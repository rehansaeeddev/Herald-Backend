<?php

namespace App\Services\Shopify;

use App\Services\Shopify\Exceptions\InvalidSessionToken;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * Verifies the session token (JWT) that App Bridge sends with every request
 * from the embedded app, and tells us which shop it belongs to.
 */
final class SessionTokenVerifier
{
    /**
     * @return array{shop: string, user_id: ?string, claims: array<string, mixed>}
     *
     * @throws InvalidSessionToken
     */
    public function verify(string $token): array
    {
        $apiKey = (string) config('shopify.api_key');
        $apiSecret = (string) config('shopify.api_secret');

        if ($apiKey === '' || $apiSecret === '') {
            throw new InvalidSessionToken('Shopify API key/secret are not configured.');
        }

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = (int) config('shopify.session_token_leeway', 10);

        try {
            // Checks the HS256 signature plus exp, nbf and iat.
            $claims = (array) JWT::decode($token, new Key($apiSecret, 'HS256'));
        } catch (Throwable $e) {
            throw new InvalidSessionToken('Session token failed verification: '.$e->getMessage(), previous: $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        if (($claims['aud'] ?? null) !== $apiKey) {
            throw new InvalidSessionToken('Session token was issued for a different app.');
        }

        // dest = "https://example.myshopify.com", iss = "https://example.myshopify.com/admin"
        $shop = ShopDomain::sanitize($claims['dest'] ?? null);
        $issuerHost = is_string($claims['iss'] ?? null)
            ? parse_url($claims['iss'], PHP_URL_HOST)
            : null;

        if ($shop === null || ! is_string($issuerHost) || strtolower($issuerHost) !== $shop) {
            throw new InvalidSessionToken('Session token has an invalid or mismatched shop.');
        }

        return [
            'shop' => $shop,
            'user_id' => isset($claims['sub']) ? (string) $claims['sub'] : null,
            'claims' => $claims,
        ];
    }
}
