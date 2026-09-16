<?php

namespace App\Services\Shopify;

use App\Services\Shopify\Exceptions\ShopifyAuthException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Talks to https://{shop}/admin/oauth/access_token:
 *  - token exchange: session token (id token) -> offline access token
 *  - refresh: refresh token -> new access token (+ rotated refresh token)
 */
final class ShopifyOAuth
{
    private const TOKEN_EXCHANGE_GRANT = 'urn:ietf:params:oauth:grant-type:token-exchange';

    private const ID_TOKEN_TYPE = 'urn:ietf:params:oauth:token-type:id_token';

    private const OFFLINE_ACCESS_TOKEN_TYPE = 'urn:shopify:params:oauth:token-type:offline-access-token';

    public function exchange(string $shop, string $idToken): AccessToken
    {
        return $this->requestToken($shop, [
            'grant_type' => self::TOKEN_EXCHANGE_GRANT,
            'subject_token' => $idToken,
            'subject_token_type' => self::ID_TOKEN_TYPE,
            'requested_token_type' => self::OFFLINE_ACCESS_TOKEN_TYPE,
            'expiring' => config('shopify.expiring_offline_tokens') ? '1' : '0',
        ]);
    }

    public function refresh(string $shop, string $refreshToken): AccessToken
    {
        return $this->requestToken($shop, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * @param  array<string, string>  $params
     */
    private function requestToken(string $shop, array $params): AccessToken
    {
        $domain = ShopDomain::sanitize($shop)
            ?? throw new ShopifyAuthException('Invalid shop domain.');

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout((int) config('shopify.http_timeout', 20))
                ->post("https://{$domain}/admin/oauth/access_token", [
                    'client_id' => (string) config('shopify.api_key'),
                    'client_secret' => (string) config('shopify.api_secret'),
                    ...$params,
                ]);
        } catch (ConnectionException $e) {
            throw new ShopifyAuthException('Could not reach Shopify: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful()) {
            throw ShopifyAuthException::fromResponse($response);
        }

        return AccessToken::fromResponse((array) $response->json());
    }
}
