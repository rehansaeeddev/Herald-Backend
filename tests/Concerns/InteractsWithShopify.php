<?php

namespace Tests\Concerns;

use App\Models\Shop;
use Firebase\JWT\JWT;
use Illuminate\Testing\TestResponse;

trait InteractsWithShopify
{
    protected string $apiKey = 'test-api-key';

    // Long enough for HS256 key-length checks (real client secrets are 38 chars).
    protected string $apiSecret = 'shpss_test_0123456789abcdef0123456789abcdef';

    protected string $shopDomain = 'herald-test.myshopify.com';

    protected function configureShopify(): void
    {
        config([
            'shopify.api_key' => $this->apiKey,
            'shopify.api_secret' => $this->apiSecret,
            'shopify.api_version' => '2026-07',
            'shopify.expiring_offline_tokens' => true,
        ]);
    }

    /**
     * A session token shaped like the ones App Bridge sends.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function sessionToken(array $overrides = [], ?string $secret = null): string
    {
        $now = time();

        $claims = array_merge([
            'iss' => "https://{$this->shopDomain}/admin",
            'dest' => "https://{$this->shopDomain}",
            'aud' => $this->apiKey,
            'sub' => '42',
            'exp' => $now + 60,
            'nbf' => $now - 1,
            'iat' => $now - 1,
            'jti' => bin2hex(random_bytes(8)),
            'sid' => bin2hex(random_bytes(8)),
        ], $overrides);

        return JWT::encode($claims, $secret ?? $this->apiSecret, 'HS256');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function installedShop(array $attributes = []): Shop
    {
        return Shop::create(array_merge([
            'domain' => $this->shopDomain,
            'access_token' => 'shpat_existing',
            'access_token_expires_at' => now()->addHour(),
            'refresh_token' => 'shprt_existing',
            'refresh_token_expires_at' => now()->addDays(90),
            'scopes' => 'read_customers,read_orders',
            'installed_at' => now()->subDay(),
        ], $attributes));
    }

    /**
     * Body of a successful expiring offline token response.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function tokenResponse(array $overrides = []): array
    {
        return array_merge([
            'access_token' => 'shpat_new',
            'scope' => 'read_customers,read_orders',
            'expires_in' => 3600,
            'refresh_token' => 'shprt_new',
            'refresh_token_expires_in' => 7776000,
        ], $overrides);
    }

    protected function tokenUrl(): string
    {
        return "https://{$this->shopDomain}/admin/oauth/access_token";
    }

    protected function graphqlUrl(): string
    {
        return "https://{$this->shopDomain}/admin/api/2026-07/graphql.json";
    }

    /**
     * POST a signed webhook with the exact raw body the HMAC was computed on.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string|null>  $headerOverrides  null removes a header
     */
    protected function postWebhook(string $uri, array $payload, array $headerOverrides = [], ?string $rawBody = null): TestResponse
    {
        $signedBody = json_encode($payload);

        $headers = array_filter(array_merge([
            'X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', $signedBody, $this->apiSecret, true)),
            'X-Shopify-Shop-Domain' => $this->shopDomain,
            'X-Shopify-Topic' => trim($uri, '/'),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], $headerOverrides), fn ($value) => $value !== null);

        return $this->call(
            'POST',
            $uri,
            [],
            [],
            [],
            $this->transformHeadersToServerVars($headers),
            $rawBody ?? $signedBody,
        );
    }
}
