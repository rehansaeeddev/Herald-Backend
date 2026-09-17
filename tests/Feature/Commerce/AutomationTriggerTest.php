<?php

namespace Tests\Feature\Commerce;

use App\Models\Automation;
use App\Models\Shop;
use App\Services\Shopify\CommerceIngest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Automations firing off the order ingest (item 31 wiring into CommerceIngest).
 */
class AutomationTriggerTest extends TestCase
{
    use RefreshDatabase;

    private function ingest(): CommerceIngest
    {
        return app(CommerceIngest::class);
    }

    private function shopWithAutomation(string $trigger = 'order_placed'): Shop
    {
        $shop = Shop::factory()->create(['country_code' => 'PK']);
        Automation::factory()->active()->create([
            'shop_id' => $shop->id,
            'trigger' => $trigger,
            'category' => 'transactional', // no consent needed
            'config' => ['templateName' => 'order_thanks', 'delayMinutes' => 5, 'language' => 'en_US'],
        ]);

        return $shop;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'id' => 7001,
            'name' => '#7001',
            'phone' => '+923001234567',
            'customer' => ['id' => 1, 'first_name' => 'Ann', 'last_name' => 'Lee'],
            'line_items' => [['title' => 'Serum', 'quantity' => 1]],
            'total_price' => '20.00',
            'currency' => 'USD',
            'financial_status' => 'paid',
            'updated_at' => '2026-09-17T11:00:00Z',
        ], $overrides);
    }

    public function test_order_placed_fires_through_the_ingest(): void
    {
        $shop = $this->shopWithAutomation('order_placed');

        $this->ingest()->upsertOrder($shop, $this->payload());

        $this->assertSame(1, $shop->scheduledSends()->count());
        $this->assertSame('order_thanks', $shop->scheduledSends()->sole()->template_name);
    }

    public function test_a_repeat_order_webhook_does_not_fire_placed_again(): void
    {
        $shop = $this->shopWithAutomation('order_placed');

        $this->ingest()->upsertOrder($shop, $this->payload(['updated_at' => '2026-09-17T11:00:00Z']));
        // A later update for the same order is not "new" — placed must not re-fire.
        $this->ingest()->upsertOrder($shop, $this->payload(['updated_at' => '2026-09-17T12:00:00Z', 'financial_status' => 'refunded']));

        $this->assertSame(1, $shop->scheduledSends()->count());
    }

    public function test_order_fulfilled_fires_on_transition(): void
    {
        $shop = $this->shopWithAutomation('order_fulfilled');

        // First seen unfulfilled → nothing.
        $this->ingest()->upsertOrder($shop, $this->payload(['fulfillment_status' => null, 'updated_at' => '2026-09-17T11:00:00Z']));
        $this->assertSame(0, $shop->scheduledSends()->count());

        // Transitions to fulfilled (newer) → fires.
        $this->ingest()->upsertOrder($shop, $this->payload(['fulfillment_status' => 'fulfilled', 'updated_at' => '2026-09-17T12:00:00Z']));
        $this->assertSame(1, $shop->scheduledSends()->count());
    }

    public function test_a_backfill_never_fires_automations(): void
    {
        $shop = $this->shopWithAutomation('order_placed');

        $this->ingest()->upsertOrder($shop, $this->payload(), fireAutomations: false);

        $this->assertSame(0, $shop->scheduledSends()->count());
    }

    public function test_a_cancelled_order_cancels_pending_sends(): void
    {
        $shop = $this->shopWithAutomation('order_placed');

        $this->ingest()->upsertOrder($shop, $this->payload(['updated_at' => '2026-09-17T11:00:00Z']));
        $this->assertSame('pending', $shop->scheduledSends()->sole()->status);

        $this->ingest()->upsertOrder($shop, $this->payload([
            'updated_at' => '2026-09-17T12:00:00Z',
            'cancelled_at' => '2026-09-17T12:00:00Z',
        ]));

        $this->assertSame('cancelled', $shop->scheduledSends()->sole()->status);
    }
}
