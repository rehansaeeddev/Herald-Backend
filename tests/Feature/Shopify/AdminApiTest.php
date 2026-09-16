<?php

namespace Tests\Feature\Shopify;

use App\Services\Shopify\AdminApi;
use App\Services\Shopify\Exceptions\ShopifyApiException;
use App\Services\Shopify\Exceptions\ShopifyAuthException;
use App\Services\Shopify\Exceptions\ShopifyReauthRequired;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class AdminApiTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopify();
        Http::preventStrayRequests();
    }

    public function test_uses_the_stored_token_while_it_is_valid(): void
    {
        $shop = $this->installedShop();

        Http::fake([$this->graphqlUrl() => Http::response(['data' => ['shop' => ['name' => 'Aurora Skin']]])]);

        $data = app(AdminApi::class)->graphql($shop, '{ shop { name } }');

        $this->assertSame('Aurora Skin', $data['shop']['name']);
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === $this->graphqlUrl()
            && $request->hasHeader('X-Shopify-Access-Token', 'shpat_existing')
            && $request['query'] === '{ shop { name } }'
            && str_contains($request->body(), '"variables":{}'));
    }

    public function test_sends_variables_as_an_object(): void
    {
        $shop = $this->installedShop();

        Http::fake([$this->graphqlUrl() => Http::response(['data' => ['order' => null]])]);

        app(AdminApi::class)->graphql($shop, 'query ($id: ID!) { order(id: $id) { id } }', [
            'id' => 'gid://shopify/Order/1',
        ]);

        Http::assertSent(fn (ClientRequest $request) => $request['variables'] === ['id' => 'gid://shopify/Order/1']);
    }

    public function test_refreshes_an_expired_access_token_first(): void
    {
        $shop = $this->installedShop(['access_token_expires_at' => now()->subMinute()]);

        Http::fake([
            $this->tokenUrl() => Http::response($this->tokenResponse([
                'access_token' => 'shpat_refreshed',
                'refresh_token' => 'shprt_rotated',
            ])),
            $this->graphqlUrl() => Http::response(['data' => ['ok' => true]]),
        ]);

        app(AdminApi::class)->graphql($shop, '{ shop { id } }');

        Http::assertSentInOrder([
            fn (ClientRequest $request) => $request->url() === $this->tokenUrl()
                && $request['grant_type'] === 'refresh_token'
                && $request['refresh_token'] === 'shprt_existing'
                && $request['client_id'] === $this->apiKey
                && $request['client_secret'] === $this->apiSecret,
            fn (ClientRequest $request) => $request->url() === $this->graphqlUrl()
                && $request->hasHeader('X-Shopify-Access-Token', 'shpat_refreshed'),
        ]);

        $shop->refresh();
        $this->assertSame('shpat_refreshed', $shop->access_token);
        $this->assertSame('shprt_rotated', $shop->refresh_token);
        $this->assertTrue($shop->access_token_expires_at->isFuture());
    }

    public function test_refreshes_a_token_that_is_about_to_expire(): void
    {
        $shop = $this->installedShop(['access_token_expires_at' => now()->addSeconds(30)]);

        Http::fake([
            $this->tokenUrl() => Http::response($this->tokenResponse(['access_token' => 'shpat_refreshed'])),
            $this->graphqlUrl() => Http::response(['data' => []]),
        ]);

        app(AdminApi::class)->graphql($shop, '{ shop { id } }');

        Http::assertSent(fn (ClientRequest $request) => $request->url() === $this->graphqlUrl()
            && $request->hasHeader('X-Shopify-Access-Token', 'shpat_refreshed'));
    }

    public function test_keeps_the_old_refresh_token_when_shopify_does_not_rotate_it(): void
    {
        $shop = $this->installedShop(['access_token_expires_at' => now()->subMinute()]);

        Http::fake([
            $this->tokenUrl() => Http::response([
                'access_token' => 'shpat_refreshed',
                'scope' => 'read_customers,read_orders',
                'expires_in' => 3600,
            ]),
            $this->graphqlUrl() => Http::response(['data' => []]),
        ]);

        app(AdminApi::class)->graphql($shop, '{ shop { id } }');

        $shop->refresh();
        $this->assertSame('shpat_refreshed', $shop->access_token);
        $this->assertSame('shprt_existing', $shop->refresh_token);
    }

    public function test_expired_refresh_token_requires_reauth(): void
    {
        $shop = $this->installedShop([
            'access_token_expires_at' => now()->subMinute(),
            'refresh_token_expires_at' => now()->subMinute(),
        ]);

        $this->expectException(ShopifyReauthRequired::class);

        try {
            app(AdminApi::class)->graphql($shop, '{ shop { id } }');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_uninstalled_shop_requires_reauth(): void
    {
        $shop = $this->installedShop();
        $shop->markUninstalled();

        $this->expectException(ShopifyReauthRequired::class);

        app(AdminApi::class)->graphql($shop, '{ shop { id } }');
    }

    public function test_rejected_refresh_token_clears_tokens_and_requires_reauth(): void
    {
        $shop = $this->installedShop(['access_token_expires_at' => now()->subMinute()]);

        Http::fake([$this->tokenUrl() => Http::response(['error' => 'invalid_grant'], 400)]);

        try {
            app(AdminApi::class)->graphql($shop, '{ shop { id } }');
            $this->fail('Expected ShopifyReauthRequired.');
        } catch (ShopifyReauthRequired) {
            // expected
        }

        $shop->refresh();
        $this->assertNull($shop->access_token);
        $this->assertNull($shop->refresh_token);
        $this->assertNull($shop->uninstalled_at);
    }

    public function test_shopify_outage_during_refresh_keeps_the_tokens(): void
    {
        $shop = $this->installedShop(['access_token_expires_at' => now()->subMinute()]);

        Http::fake([$this->tokenUrl() => Http::response('Service Unavailable', 503)]);

        try {
            app(AdminApi::class)->graphql($shop, '{ shop { id } }');
            $this->fail('Expected an exception.');
        } catch (ShopifyAuthException $e) {
            $this->assertSame(503, $e->getCode());
        }

        $shop->refresh();
        $this->assertSame('shprt_existing', $shop->refresh_token);
    }

    public function test_revoked_access_token_clears_tokens_and_requires_reauth(): void
    {
        $shop = $this->installedShop();

        Http::fake([$this->graphqlUrl() => Http::response(['errors' => '[API] Invalid API key or access token'], 401)]);

        try {
            app(AdminApi::class)->graphql($shop, '{ shop { id } }');
            $this->fail('Expected ShopifyReauthRequired.');
        } catch (ShopifyReauthRequired) {
            // expected
        }

        $this->assertNull($shop->fresh()->access_token);
    }

    public function test_graphql_errors_throw(): void
    {
        $shop = $this->installedShop();

        Http::fake([$this->graphqlUrl() => Http::response([
            'errors' => [['message' => "Field 'nope' doesn't exist on type 'Shop'"]],
        ])]);

        $this->expectException(ShopifyApiException::class);
        $this->expectExceptionMessage("Field 'nope'");

        app(AdminApi::class)->graphql($shop, '{ shop { nope } }');
    }

    public function test_http_errors_throw(): void
    {
        $shop = $this->installedShop();

        Http::fake([$this->graphqlUrl() => Http::response('Internal Server Error', 500)]);

        $this->expectException(ShopifyApiException::class);
        $this->expectExceptionCode(500);

        app(AdminApi::class)->graphql($shop, '{ shop { id } }');
    }
}
