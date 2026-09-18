<?php

namespace Tests\Feature\Shopify;

use App\Models\Shop;
use App\Models\WebhookRejection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/**
 * The two dashboard health signals recorded in VerifyShopifyWebhook: a verified
 * webhook stamps delivery on the shop; a failed HMAC from a known shop appends a
 * rejection. Both are throttled at the database so a busy shop is never a write
 * per event. A simple, no-external-call webhook (app/scopes_update) drives them.
 */
class WebhookHealthSignalsTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        Http::preventStrayRequests();
    }

    private function goodWebhook(array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->postWebhook('/webhooks/app/scopes_update', [
            'current' => ['read_customers', 'read_orders'],
        ], array_merge(['X-Shopify-Topic' => 'orders/create'], $headers));
    }

    private function forgedWebhook(): \Illuminate\Testing\TestResponse
    {
        return $this->postWebhook('/webhooks/app/scopes_update', ['current' => ['read_orders']], [
            'X-Shopify-Hmac-Sha256' => base64_encode('forged'),
        ]);
    }

    public function test_a_verified_webhook_stamps_delivery_on_the_shop(): void
    {
        Carbon::setTestNow('2026-09-18 12:00:00');
        $this->installedShop();

        $this->goodWebhook()->assertOk();

        $shop = Shop::query()->sole();
        $this->assertTrue(now()->equalTo($shop->last_webhook_received_at));
        $this->assertSame('orders/create', $shop->last_webhook_topic);
    }

    public function test_delivery_stamp_is_throttled_to_once_a_minute(): void
    {
        Carbon::setTestNow('2026-09-18 12:00:00');
        $this->installedShop();

        $this->goodWebhook()->assertOk();
        $first = Shop::query()->sole()->last_webhook_received_at;

        // 30s later — inside the throttle window, so the timestamp must not move.
        Carbon::setTestNow(now()->addSeconds(30));
        $this->goodWebhook()->assertOk();
        $this->assertTrue($first->equalTo(Shop::query()->sole()->last_webhook_received_at));

        // Past a minute — it advances again.
        Carbon::setTestNow($first->copy()->addSeconds(90));
        $this->goodWebhook()->assertOk();
        $this->assertTrue(now()->equalTo(Shop::query()->sole()->last_webhook_received_at));
    }

    public function test_a_failed_hmac_from_a_known_shop_records_a_rejection(): void
    {
        $shop = $this->installedShop();

        $this->forgedWebhook()->assertUnauthorized();

        $this->assertDatabaseCount('webhook_rejections', 1);
        $this->assertDatabaseHas('webhook_rejections', ['shop_id' => $shop->id]);
    }

    public function test_a_failed_hmac_from_an_unknown_shop_records_nothing(): void
    {
        // No installed shop for this domain — junk from an unknown store is dropped.
        $this->forgedWebhook()->assertUnauthorized();

        $this->assertDatabaseCount('webhook_rejections', 0);
    }

    public function test_rejection_recording_is_throttled_to_once_a_minute(): void
    {
        Carbon::setTestNow('2026-09-18 12:00:00');
        $this->installedShop();

        $this->forgedWebhook()->assertUnauthorized();
        Carbon::setTestNow(now()->addSeconds(20));
        $this->forgedWebhook()->assertUnauthorized();

        $this->assertDatabaseCount('webhook_rejections', 1);
    }

    public function test_prune_command_deletes_rejections_older_than_48h(): void
    {
        Carbon::setTestNow('2026-09-18 12:00:00');
        $shop = $this->installedShop();

        WebhookRejection::create(['shop_id' => $shop->id, 'topic' => 't'])
            ->forceFill(['created_at' => now()->subHours(50)])->save();
        WebhookRejection::create(['shop_id' => $shop->id, 'topic' => 't'])
            ->forceFill(['created_at' => now()->subHours(10)])->save();

        $this->artisan('webhooks:prune-rejections')->assertSuccessful();

        $this->assertDatabaseCount('webhook_rejections', 1);
    }
}
