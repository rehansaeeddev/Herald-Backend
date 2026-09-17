<?php

namespace Tests\Feature\Commerce;

use App\Models\Automation;
use App\Models\Contact;
use App\Models\Order;
use App\Models\ScheduledSend;
use App\Models\Shop;
use App\Services\Commerce\AutomationScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AutomationSchedulerTest extends TestCase
{
    use RefreshDatabase;

    private function scheduler(): AutomationScheduler
    {
        return app(AutomationScheduler::class);
    }

    private function orderAutomation(Shop $shop, array $overrides = []): Automation
    {
        return Automation::factory()->active()->create(array_merge([
            'shop_id' => $shop->id,
            'trigger' => 'order_placed',
            'category' => 'transactional',
            'config' => ['templateName' => 'order_thanks', 'delayMinutes' => 10, 'language' => 'en_US'],
        ], $overrides));
    }

    private function order(Shop $shop, array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'shop_id' => $shop->id, 'order_id' => 'ORD1', 'wa_id' => '923001234567',
        ], $overrides));
    }

    public function test_order_placed_enqueues_one_send_per_active_automation(): void
    {
        $shop = Shop::factory()->create();
        $automation = $this->orderAutomation($shop);
        // Ignored: paused one, and an active automation on a different trigger.
        $this->orderAutomation($shop, ['status' => 'paused']);
        Automation::factory()->active()->create(['shop_id' => $shop->id, 'trigger' => 'cart_abandoned']);

        $order = $this->order($shop);

        $this->assertSame(1, $this->scheduler()->fireOrderTriggers($shop, $order, true, null));

        $send = $shop->scheduledSends()->sole();
        $this->assertSame('automation_send', $send->kind);
        $this->assertSame("order:ORD1:auto:{$automation->id}:1", $send->dedupe_key);
        $this->assertSame('923001234567', $send->wa_id);
        $this->assertSame('order_thanks', $send->template_name);
        $this->assertFalse($send->is_marketing);            // transactional category
        $this->assertTrue($send->run_at->between(now()->addMinutes(9), now()->addMinutes(11)));
    }

    public function test_order_fulfilled_fires_only_on_transition_into_fulfilled(): void
    {
        $shop = Shop::factory()->create();
        $this->orderAutomation($shop, ['trigger' => 'order_fulfilled']);
        $order = $this->order($shop, ['fulfillment_status' => 'fulfilled']);

        // Already fulfilled before this webhook → no fire.
        $this->assertSame(0, $this->scheduler()->fireOrderTriggers($shop, $order, false, 'fulfilled'));
        // Transition unfulfilled → fulfilled → fires once.
        $this->assertSame(1, $this->scheduler()->fireOrderTriggers($shop, $order, false, null));
    }

    public function test_an_order_without_a_wa_id_is_skipped(): void
    {
        $shop = Shop::factory()->create();
        $this->orderAutomation($shop);
        $order = $this->order($shop, ['wa_id' => null]);

        $this->assertSame(0, $this->scheduler()->fireOrderTriggers($shop, $order, true, null));
    }

    public function test_a_retried_webhook_never_enqueues_twice(): void
    {
        $shop = Shop::factory()->create();
        $this->orderAutomation($shop);
        $order = $this->order($shop);

        $this->assertSame(1, $this->scheduler()->fireOrderTriggers($shop, $order, true, null));
        $this->assertSame(0, $this->scheduler()->fireOrderTriggers($shop, $order, true, null)); // retry
        $this->assertSame(1, $shop->scheduledSends()->count());
    }

    public function test_multi_step_automation_enqueues_cumulative_delays(): void
    {
        $shop = Shop::factory()->create();
        // No config template → the send spec comes from the step rows.
        $automation = $this->orderAutomation($shop, ['config' => ['language' => 'en_US']]);
        $automation->steps()->createMany([
            ['position' => 1, 'template_name' => 'order_thanks', 'delay_minutes' => 0],
            ['position' => 2, 'template_name' => 'review_request', 'delay_minutes' => 60],
        ]);

        $order = $this->order($shop);

        $this->assertSame(2, $this->scheduler()->fireOrderTriggers($shop, $order, true, null));

        $sends = $shop->scheduledSends()->orderBy('id')->get();
        $this->assertSame(
            ["order:ORD1:auto:{$automation->id}:1", "order:ORD1:auto:{$automation->id}:2"],
            $sends->pluck('dedupe_key')->all(),
        );
        $this->assertTrue($sends[0]->run_at->between(now()->subMinute(), now()->addMinute()));            // +0
        $this->assertTrue($sends[1]->run_at->between(now()->addMinutes(59), now()->addMinutes(61)));      // +60 cumulative
    }

    public function test_marketing_is_skipped_without_a_subscribed_contact(): void
    {
        $shop = Shop::factory()->create();
        $this->orderAutomation($shop, ['category' => 'custom']); // marketing
        $order = $this->order($shop, ['wa_id' => '923009999999']);

        // No contact at all → skip.
        $this->assertSame(0, $this->scheduler()->fireOrderTriggers($shop, $order, true, null));

        // An unsubscribed contact → still skip.
        Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923009999999', 'consent_status' => 'unsubscribed']);
        $this->assertSame(0, $this->scheduler()->fireOrderTriggers($shop, $order, true, null));

        $this->assertSame(0, $shop->scheduledSends()->count());
    }

    public function test_marketing_enqueues_and_links_a_subscribed_contact(): void
    {
        $shop = Shop::factory()->create();
        $this->orderAutomation($shop, ['category' => 'custom']); // marketing
        $contact = Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923009999999', 'consent_status' => 'subscribed']);
        $order = $this->order($shop, ['wa_id' => '923009999999']);

        $this->assertSame(1, $this->scheduler()->fireOrderTriggers($shop, $order, true, null));

        $send = $shop->scheduledSends()->sole();
        $this->assertTrue($send->is_marketing);
        $this->assertSame($contact->id, $send->contact_id);
    }

    public function test_cancel_for_order_cancels_pending_sends_by_order_key(): void
    {
        $shop = Shop::factory()->create();
        $target = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'pending', 'dedupe_key' => 'order:ORD1:auto:9:1']);
        $other = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'pending', 'dedupe_key' => 'order:ORD2:auto:9:1']);
        $sent = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'sent', 'dedupe_key' => 'order:ORD1:auto:9:2']);

        $this->assertSame(1, $this->scheduler()->cancelForOrder($shop, 'ORD1'));

        $this->assertSame('cancelled', $target->fresh()->status);
        $this->assertSame('pending', $other->fresh()->status);   // different order
        $this->assertSame('sent', $sent->fresh()->status);       // not pending
    }
}
