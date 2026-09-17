<?php

namespace Tests\Feature\Commerce;

use App\Models\Automation;
use App\Models\Checkout;
use App\Models\ScheduledSend;
use App\Models\Shop;
use App\Services\Commerce\RecoveryScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecoverySchedulerTest extends TestCase
{
    use RefreshDatabase;

    private function scheduler(): RecoveryScheduler
    {
        return app(RecoveryScheduler::class);
    }

    private function recoveryAutomation(Shop $shop, array $overrides = []): Automation
    {
        return Automation::factory()->active()->create(array_merge([
            'shop_id' => $shop->id,
            'trigger' => 'cart_abandoned',
            'category' => 'recovery',
            'config' => ['templateName' => 'cart_reminder_1', 'delayMinutes' => 30, 'language' => 'en_US'],
        ], $overrides));
    }

    public function test_enqueues_one_send_per_active_cart_abandoned_automation(): void
    {
        $shop = Shop::factory()->create();
        $automation = $this->recoveryAutomation($shop);
        // Ignored: paused one, and an active non-cart trigger.
        $this->recoveryAutomation($shop, ['status' => 'paused']);
        Automation::factory()->active()->create(['shop_id' => $shop->id, 'trigger' => 'order_placed']);

        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'checkout_id' => 'CHK1', 'wa_id' => '923001234567', 'status' => 'open']);

        $this->assertSame(1, $this->scheduler()->scheduleForCheckout($shop, $checkout));

        $send = $shop->scheduledSends()->sole();
        $this->assertSame('automation_send', $send->kind);
        $this->assertSame("auto:CHK1:{$automation->id}", $send->dedupe_key);
        $this->assertSame('923001234567', $send->wa_id);
        $this->assertSame('cart_reminder_1', $send->template_name);
        $this->assertTrue($send->is_marketing);            // recovery category
        $this->assertTrue($send->run_at->between(now()->addMinutes(29), now()->addMinutes(31)));
    }

    public function test_skips_when_not_open_or_no_phone_or_no_template(): void
    {
        $shop = Shop::factory()->create();
        $this->recoveryAutomation($shop);

        $recovered = Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        $noPhone = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => null, 'status' => 'open']);

        $this->assertSame(0, $this->scheduler()->scheduleForCheckout($shop, $recovered));
        $this->assertSame(0, $this->scheduler()->scheduleForCheckout($shop, $noPhone));

        // Automation with no template → nothing to send.
        $shop->automations()->delete();
        $this->recoveryAutomation($shop, ['config' => ['delayMinutes' => 30]]);
        $open = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'status' => 'open']);
        $this->assertSame(0, $this->scheduler()->scheduleForCheckout($shop, $open));
    }

    public function test_is_idempotent(): void
    {
        $shop = Shop::factory()->create();
        $this->recoveryAutomation($shop);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'checkout_id' => 'CHK1', 'wa_id' => '923001234567', 'status' => 'open']);

        $this->assertSame(1, $this->scheduler()->scheduleForCheckout($shop, $checkout));
        $this->assertSame(0, $this->scheduler()->scheduleForCheckout($shop, $checkout)); // no duplicate
        $this->assertSame(1, $shop->scheduledSends()->count());
    }

    public function test_transactional_automation_is_not_marketing(): void
    {
        $shop = Shop::factory()->create();
        $this->recoveryAutomation($shop, ['category' => 'transactional']);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'status' => 'open']);

        $this->scheduler()->scheduleForCheckout($shop, $checkout);

        $this->assertFalse($shop->scheduledSends()->sole()->is_marketing);
    }

    public function test_cancel_cancels_pending_recovery_by_checkout_key(): void
    {
        $shop = Shop::factory()->create();
        $target = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'pending', 'dedupe_key' => 'auto:CHK1:9']);
        $other = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'pending', 'dedupe_key' => 'auto:CHK2:9']);
        $alreadySent = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'sent', 'dedupe_key' => 'auto:CHK1:8']);

        $cancelled = $this->scheduler()->cancelForCheckout($shop, ['CHK1', null]);

        $this->assertSame(1, $cancelled);
        $this->assertSame('cancelled', $target->fresh()->status);
        $this->assertSame('pending', $other->fresh()->status);     // different checkout
        $this->assertSame('sent', $alreadySent->fresh()->status);  // not pending
    }
}
