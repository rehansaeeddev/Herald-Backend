<?php

namespace Tests\Feature\Shopify;

use App\Models\Shop;
use App\Services\WhatsApp\MediaStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopify();
        Http::preventStrayRequests();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function webhookUris(): array
    {
        return [
            'app/uninstalled' => ['/webhooks/app/uninstalled'],
            'app/scopes_update' => ['/webhooks/app/scopes_update'],
            'customers/data_request' => ['/webhooks/customers/data_request'],
            'customers/redact' => ['/webhooks/customers/redact'],
            'shop/redact' => ['/webhooks/shop/redact'],
            'checkouts' => ['/webhooks/checkouts'],
            'orders' => ['/webhooks/orders'],
            'products' => ['/webhooks/products'],
            'inventory' => ['/webhooks/inventory'],
        ];
    }

    #[DataProvider('webhookUris')]
    public function test_every_webhook_rejects_a_bad_signature(string $uri): void
    {
        $this->installedShop();

        $this->postWebhook($uri, ['id' => 1], ['X-Shopify-Hmac-Sha256' => base64_encode('forged')])
            ->assertUnauthorized();

        $this->assertTrue(Shop::query()->sole()->isInstalled());
    }

    #[DataProvider('webhookUris')]
    public function test_every_webhook_rejects_a_missing_signature(string $uri): void
    {
        $this->postWebhook($uri, ['id' => 1], ['X-Shopify-Hmac-Sha256' => null])
            ->assertUnauthorized();
    }

    public function test_tampered_body_is_rejected(): void
    {
        $this->installedShop();

        // Signature is for {"current":["read_orders"]}, body says something else.
        $this->postWebhook(
            '/webhooks/app/scopes_update',
            ['current' => ['read_orders']],
            rawBody: json_encode(['current' => ['write_everything']]),
        )->assertUnauthorized();

        $this->assertSame('read_customers,read_orders', Shop::query()->sole()->scopes);
    }

    public function test_signature_with_another_secret_is_rejected(): void
    {
        $body = json_encode(['id' => 1]);

        $this->postWebhook('/webhooks/app/uninstalled', ['id' => 1], [
            'X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', $body, 'shpss_wrong_0123456789abcdef0123456789abcdef', true)),
        ])->assertUnauthorized();
    }

    public function test_invalid_shop_domain_header_is_rejected(): void
    {
        $this->postWebhook('/webhooks/app/uninstalled', ['id' => 1], [
            'X-Shopify-Shop-Domain' => 'evil.example.com',
        ])->assertStatus(400);
    }

    public function test_app_uninstalled_clears_the_tokens(): void
    {
        $this->installedShop();

        $this->postWebhook('/webhooks/app/uninstalled', [
            'id' => 1,
            'domain' => $this->shopDomain,
            'myshopify_domain' => $this->shopDomain,
        ])->assertOk();

        $shop = Shop::query()->sole();
        $this->assertNull($shop->access_token);
        $this->assertNull($shop->access_token_expires_at);
        $this->assertNull($shop->refresh_token);
        $this->assertNull($shop->refresh_token_expires_at);
        $this->assertNotNull($shop->uninstalled_at);
        $this->assertFalse($shop->isInstalled());
    }

    public function test_app_uninstalled_sweeps_the_shops_cached_media(): void
    {
        Storage::fake('local');
        $shop = $this->installedShop();
        $store = app(MediaStore::class);
        $store->write($shop->id, 'MEDIA_1', 'the-image-bytes', 'image/jpeg');

        // Another shop's media stays put.
        $otherShop = Shop::factory()->create();
        $store->write($otherShop->id, 'FOREIGN', 'x', 'image/jpeg');

        $this->postWebhook('/webhooks/app/uninstalled', [
            'id' => 1,
            'domain' => $this->shopDomain,
            'myshopify_domain' => $this->shopDomain,
        ])->assertOk();

        Storage::disk('local')->assertMissing($store->path($shop->id, 'MEDIA_1'));
        Storage::disk('local')->assertExists($store->path($otherShop->id, 'FOREIGN'));
    }

    public function test_app_uninstalled_for_an_unknown_shop_is_acknowledged(): void
    {
        $this->postWebhook('/webhooks/app/uninstalled', ['id' => 1])->assertOk();

        $this->assertDatabaseCount('shops', 0);
    }

    public function test_scopes_update_saves_the_current_scopes(): void
    {
        $this->installedShop();

        $this->postWebhook('/webhooks/app/scopes_update', [
            'id' => 1,
            'previous' => ['read_customers', 'read_orders'],
            'current' => ['read_customers', 'read_orders', 'write_orders'],
            'updated_at' => '2026-09-16T12:00:00-04:00',
        ])->assertOk();

        $this->assertSame('read_customers,read_orders,write_orders', Shop::query()->sole()->scopes);
    }

    public function test_customer_compliance_webhooks_are_acknowledged(): void
    {
        $this->postWebhook('/webhooks/customers/data_request', [
            'shop_id' => 1,
            'shop_domain' => $this->shopDomain,
            'customer' => ['id' => 191167, 'email' => 'john@example.com', 'phone' => '555-625-1199'],
            'orders_requested' => [299938],
            'data_request' => ['id' => 9999],
        ])->assertOk();

        $this->postWebhook('/webhooks/customers/redact', [
            'shop_id' => 1,
            'shop_domain' => $this->shopDomain,
            'customer' => ['id' => 191167, 'email' => 'john@example.com', 'phone' => '555-625-1199'],
            'orders_to_redact' => [299938, 280263],
        ])->assertOk();
    }

    public function test_shop_redact_deletes_the_shop(): void
    {
        $this->installedShop();
        Shop::create(['domain' => 'another-store.myshopify.com']);

        $this->postWebhook('/webhooks/shop/redact', [
            'shop_id' => 1,
            'shop_domain' => $this->shopDomain,
        ])->assertOk();

        $this->assertDatabaseMissing('shops', ['domain' => $this->shopDomain]);
        $this->assertDatabaseHas('shops', ['domain' => 'another-store.myshopify.com']);
    }

    public function test_webhooks_only_accept_post(): void
    {
        $this->get('/webhooks/app/uninstalled')->assertMethodNotAllowed();
    }
}
