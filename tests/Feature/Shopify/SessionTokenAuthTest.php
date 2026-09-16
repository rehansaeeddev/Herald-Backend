<?php

namespace Tests\Feature\Shopify;

use App\Models\Shop;
use App\Services\Shopify\Exceptions\ShopifyReauthRequired;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class SessionTokenAuthTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopify();
        Http::preventStrayRequests();
    }

    public function test_missing_token_is_rejected_with_the_retry_header(): void
    {
        $this->getJson('/api/herald/shop')
            ->assertUnauthorized()
            ->assertHeader('X-Shopify-Retry-Invalid-Session-Request', '1');
    }

    /**
     * @return array<string, array{Closure(self): string}>
     */
    public static function invalidTokens(): array
    {
        return [
            'not a jwt' => [fn (self $test) => 'not-a-jwt'],
            'wrong signature' => [fn (self $test) => $test->sessionToken([], 'shpss_other_0123456789abcdef0123456789abcdef')],
            'expired' => [fn (self $test) => $test->sessionToken(['exp' => time() - 60])],
            'not yet valid' => [fn (self $test) => $test->sessionToken(['nbf' => time() + 120])],
            'other app' => [fn (self $test) => $test->sessionToken(['aud' => 'another-app'])],
            'iss and dest differ' => [fn (self $test) => $test->sessionToken([
                'iss' => 'https://someone-else.myshopify.com/admin',
            ])],
            'dest is not a shop' => [fn (self $test) => $test->sessionToken([
                'iss' => 'https://evil.example.com/admin',
                'dest' => 'https://evil.example.com',
            ])],
            'no dest' => [fn (self $test) => $test->sessionToken(['dest' => null])],
        ];
    }

    /**
     * @param  Closure(self): string  $makeToken
     */
    #[DataProvider('invalidTokens')]
    public function test_invalid_tokens_are_rejected(Closure $makeToken): void
    {
        $this->installedShop();

        $this->withToken($makeToken($this))
            ->getJson('/api/herald/shop')
            ->assertUnauthorized()
            ->assertHeader('X-Shopify-Retry-Invalid-Session-Request', '1');

        Http::assertNothingSent();
    }

    public function test_installed_shop_is_authenticated_without_calling_shopify(): void
    {
        $this->installedShop();

        $response = $this->withToken($this->sessionToken())
            ->getJson('/api/herald/shop')
            ->assertOk()
            ->assertJsonPath('shop.domain', $this->shopDomain)
            ->assertJsonPath('shop.scopes', 'read_customers,read_orders')
            ->assertJsonMissingPath('shop.access_token');

        $this->assertStringNotContainsString('shpat_', $response->getContent());
        $this->assertStringNotContainsString('shprt_', $response->getContent());
        Http::assertNothingSent();
    }

    public function test_token_inside_the_clock_skew_leeway_is_accepted(): void
    {
        $this->installedShop();

        $this->withToken($this->sessionToken(['exp' => time() - 5]))
            ->getJson('/api/herald/shop')
            ->assertOk();
    }

    public function test_id_token_query_param_is_accepted(): void
    {
        $this->installedShop();

        $this->getJson('/api/herald/shop?id_token='.$this->sessionToken())
            ->assertOk()
            ->assertJsonPath('shop.domain', $this->shopDomain);
    }

    public function test_new_shop_is_installed_with_token_exchange(): void
    {
        Http::fake([$this->tokenUrl() => Http::response($this->tokenResponse())]);

        $token = $this->sessionToken();

        $this->withToken($token)
            ->getJson('/api/herald/shop')
            ->assertOk()
            ->assertJsonPath('shop.domain', $this->shopDomain);

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === $this->tokenUrl()
            && $request->method() === 'POST'
            && $request->isJson()
            && $request['client_id'] === $this->apiKey
            && $request['client_secret'] === $this->apiSecret
            && $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:token-exchange'
            && $request['subject_token'] === $token
            && $request['subject_token_type'] === 'urn:ietf:params:oauth:token-type:id_token'
            && $request['requested_token_type'] === 'urn:shopify:params:oauth:token-type:offline-access-token'
            && $request['expiring'] === '1');

        $shop = Shop::query()->where('domain', $this->shopDomain)->sole();

        $this->assertSame('shpat_new', $shop->access_token);
        $this->assertSame('shprt_new', $shop->refresh_token);
        $this->assertSame('read_customers,read_orders', $shop->scopes);
        $this->assertTrue($shop->access_token_expires_at->between(now()->addMinutes(59), now()->addMinutes(61)));
        $this->assertTrue($shop->refresh_token_expires_at->between(now()->addDays(89), now()->addDays(91)));
        $this->assertNotNull($shop->installed_at);
        $this->assertNull($shop->uninstalled_at);

        // Tokens are encrypted at rest.
        $raw = DB::table('shops')->where('domain', $this->shopDomain)->first();
        $this->assertStringNotContainsString('shpat_new', $raw->access_token);
        $this->assertStringNotContainsString('shprt_new', $raw->refresh_token);
    }

    public function test_the_next_request_reuses_the_stored_token(): void
    {
        Http::fake([$this->tokenUrl() => Http::response($this->tokenResponse())]);

        $this->withToken($this->sessionToken())->getJson('/api/herald/shop')->assertOk();
        $this->withToken($this->sessionToken())->getJson('/api/herald/shop')->assertOk();

        Http::assertSentCount(1);
    }

    public function test_reinstalled_shop_runs_token_exchange_again(): void
    {
        $this->installedShop([
            'access_token' => null,
            'access_token_expires_at' => null,
            'refresh_token' => null,
            'refresh_token_expires_at' => null,
            'installed_at' => now()->subMonth(),
            'uninstalled_at' => now()->subDay(),
        ]);

        Http::fake([$this->tokenUrl() => Http::response($this->tokenResponse())]);

        $this->withToken($this->sessionToken())->getJson('/api/herald/shop')->assertOk();

        $shop = Shop::query()->where('domain', $this->shopDomain)->sole();
        $this->assertSame('shpat_new', $shop->access_token);
        $this->assertNull($shop->uninstalled_at);
        $this->assertTrue($shop->installed_at->isAfter(now()->subMinute()));
        Http::assertSentCount(1);
    }

    public function test_expired_refresh_token_falls_back_to_token_exchange(): void
    {
        $installedAt = now()->subMonths(4)->startOfSecond();

        $this->installedShop([
            'access_token_expires_at' => now()->subHour(),
            'refresh_token_expires_at' => now()->subMinute(),
            'installed_at' => $installedAt,
        ]);

        Http::fake([$this->tokenUrl() => Http::response($this->tokenResponse())]);

        $this->withToken($this->sessionToken())->getJson('/api/herald/shop')->assertOk();

        Http::assertSent(fn (ClientRequest $request) => $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:token-exchange');

        $shop = Shop::query()->where('domain', $this->shopDomain)->sole();
        $this->assertSame('shpat_new', $shop->access_token);
        // Not a new install, so installed_at is kept.
        $this->assertTrue($shop->installed_at->equalTo($installedAt));
    }

    public function test_failed_token_exchange_returns_401_with_the_retry_header(): void
    {
        Http::fake([$this->tokenUrl() => Http::response([
            'error' => 'invalid_subject_token',
            'error_description' => 'Token is invalid',
        ], 400)]);

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/shop')
            ->assertUnauthorized()
            ->assertHeader('X-Shopify-Retry-Invalid-Session-Request', '1');

        $this->assertDatabaseMissing('shops', ['domain' => $this->shopDomain]);
    }

    public function test_reauth_errors_inside_api_routes_become_retryable_401s(): void
    {
        Route::middleware(['api', 'shopify.session'])
            ->get('/api/herald/_test-reauth', fn () => throw new ShopifyReauthRequired('token revoked'));

        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/_test-reauth')
            ->assertUnauthorized()
            ->assertHeader('X-Shopify-Retry-Invalid-Session-Request', '1');
    }
}
