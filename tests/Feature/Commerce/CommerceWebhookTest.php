<?php

namespace Tests\Feature\Commerce;

use App\Models\Automation;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\ScheduledSend;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class CommerceWebhookTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function checkoutPayload(array $overrides = []): array
    {
        return array_merge([
            'id' => 987654321,
            'token' => 'chk_tok_1',
            'email' => 'john@example.com',
            'phone' => '+92 300 1234567',
            'customer' => ['id' => 191167, 'first_name' => 'John', 'last_name' => 'Doe'],
            'line_items' => [['title' => 'Overnight Serum', 'quantity' => 2]],
            'total_price' => '39.90',
            'currency' => 'USD',
            'updated_at' => '2026-09-17T10:00:00Z',
        ], $overrides);
    }

    private function orderPayload(array $overrides = []): array
    {
        return array_merge([
            'id' => 5001,
            'name' => '#1043',
            'email' => 'john@example.com',
            'phone' => '+923001234567',
            'customer' => ['id' => 191167, 'first_name' => 'John', 'last_name' => 'Doe'],
            'line_items' => [['title' => 'Overnight Serum', 'quantity' => 1]],
            'total_price' => '39.90',
            'currency' => 'USD',
            'financial_status' => 'paid',
            'payment_gateway_names' => ['bogus'],
            'updated_at' => '2026-09-17T11:00:00Z',
        ], $overrides);
    }

    public function test_checkout_create_ingests_and_maps_fields(): void
    {
        $shop = $this->installedShop();

        $this->postWebhook('/webhooks/checkouts', $this->checkoutPayload())->assertStatus(200);

        $checkout = $shop->checkouts()->first();
        $this->assertSame('987654321', $checkout->checkout_id);
        $this->assertSame('191167', $checkout->shopify_customer_id);
        $this->assertSame('John Doe', $checkout->customer_name);
        $this->assertSame('923001234567', $checkout->wa_id);        // normalized
        $this->assertSame(3990, $checkout->total_cents);            // string→minor units
        $this->assertSame('open', $checkout->status);
    }

    public function test_completed_checkout_is_recovered_and_not_downgraded(): void
    {
        $shop = $this->installedShop();

        $this->postWebhook('/webhooks/checkouts', $this->checkoutPayload([
            'completed_at' => '2026-09-17T10:05:00Z',
            'updated_at' => '2026-09-17T10:05:00Z',
        ]))->assertStatus(200);
        $this->assertSame('recovered', $shop->checkouts()->first()->status);

        // A later open update (newer timestamp) must NOT downgrade it.
        $this->postWebhook('/webhooks/checkouts', $this->checkoutPayload([
            'updated_at' => '2026-09-17T10:10:00Z',
        ]))->assertStatus(200);
        $this->assertSame('recovered', $shop->checkouts()->first()->status);
    }

    public function test_stale_webhook_is_skipped(): void
    {
        $shop = $this->installedShop();

        $this->postWebhook('/webhooks/checkouts', $this->checkoutPayload([
            'updated_at' => '2026-09-17T12:00:00Z', 'total_price' => '50.00',
        ]))->assertStatus(200);

        // Older delivery arrives late — must be ignored.
        $this->postWebhook('/webhooks/checkouts', $this->checkoutPayload([
            'updated_at' => '2026-09-17T09:00:00Z', 'total_price' => '10.00',
        ]))->assertStatus(200);

        $this->assertSame(5000, $shop->checkouts()->first()->total_cents); // unchanged
    }

    public function test_order_ingests_detects_cod_and_flips_checkout(): void
    {
        $shop = $this->installedShop();
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'checkout_id' => 'chk_tok_1', 'status' => 'open']);

        $this->postWebhook('/webhooks/orders', $this->orderPayload([
            'checkout_token' => 'chk_tok_1',                       // matches by token
            'payment_gateway_names' => ['Cash on Delivery (COD)'],
        ]))->assertStatus(200);

        $order = $shop->orders()->first();
        $this->assertSame('5001', $order->order_id);
        $this->assertTrue($order->is_cod);
        $this->assertSame('none', $order->cod_status);            // never inferred from paid

        $checkout->refresh();
        $this->assertSame('recovered', $checkout->status);
        $this->assertSame('5001', $checkout->recovered_order_id);
    }

    public function test_order_upsert_preserves_cod_across_updates(): void
    {
        $shop = $this->installedShop();

        $this->postWebhook('/webhooks/orders', $this->orderPayload([
            'payment_gateway_names' => ['Cash on Delivery (COD)'], 'updated_at' => '2026-09-17T11:00:00Z',
        ]))->assertStatus(200);

        // A later update without gateway data must not flip is_cod back to false.
        $this->postWebhook('/webhooks/orders', $this->orderPayload([
            'payment_gateway_names' => [], 'fulfillment_status' => 'fulfilled', 'updated_at' => '2026-09-17T12:00:00Z',
        ]))->assertStatus(200);

        $order = $shop->orders()->first();
        $this->assertTrue($order->is_cod);
        $this->assertSame('fulfilled', $order->fulfillment_status);
    }

    public function test_missing_customer_fields_do_not_error(): void
    {
        $shop = $this->installedShop();

        // No PCD approval: customer/phone/email/line_items absent.
        $this->postWebhook('/webhooks/orders', [
            'id' => 6001, 'name' => '#2000', 'total_price' => '10.00', 'currency' => 'USD',
            'updated_at' => '2026-09-17T11:00:00Z',
        ])->assertStatus(200);

        $order = $shop->orders()->first();
        $this->assertSame('6001', $order->order_id);
        $this->assertNull($order->wa_id);
        $this->assertNull($order->customer_name);
        $this->assertSame([], $order->line_items);
        $this->assertSame(1000, $order->total_cents);
    }

    public function test_unknown_shop_is_a_no_op(): void
    {
        // No installed shop for this domain.
        $this->postWebhook('/webhooks/orders', $this->orderPayload())->assertStatus(200);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_abandoned_checkout_enqueues_recovery_when_an_automation_is_active(): void
    {
        $shop = $this->installedShop();
        Automation::factory()->active()->create([
            'shop_id' => $shop->id, 'trigger' => 'cart_abandoned',
            'config' => ['templateName' => 'cart_reminder_1', 'delayMinutes' => 60],
        ]);

        $this->postWebhook('/webhooks/checkouts', $this->checkoutPayload())->assertStatus(200);

        $this->assertSame(1, $shop->scheduledSends()->where('status', 'pending')->count());
    }

    public function test_order_webhook_cancels_the_checkouts_pending_recovery(): void
    {
        $shop = $this->installedShop();
        $send = ScheduledSend::factory()->create([
            'shop_id' => $shop->id, 'status' => 'pending', 'dedupe_key' => 'auto:987654321:5',
        ]);

        // The order references the checkout by id.
        $this->postWebhook('/webhooks/orders', $this->orderPayload(['checkout_id' => 987654321]))->assertStatus(200);

        $this->assertSame('cancelled', $send->fresh()->status);
    }
}
