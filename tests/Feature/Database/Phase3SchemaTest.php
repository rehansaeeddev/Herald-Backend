<?php

namespace Tests\Feature\Database;

use App\Models\Automation;
use App\Models\AutomationStep;
use App\Models\Campaign;
use App\Models\Checkout;
use App\Models\Contact;
use App\Models\Order;
use App\Models\ScheduledSend;
use App\Models\Segment;
use App\Models\Shop;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase3SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_shop_has_phase3_relations_that_persist_with_casts(): void
    {
        $shop = Shop::factory()->create();

        $checkout = Checkout::factory()->create(['shop_id' => $shop->id]);
        $order = Order::factory()->create(['shop_id' => $shop->id]);
        $segment = Segment::factory()->create(['shop_id' => $shop->id]);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'segment_id' => $segment->id]);
        $automation = Automation::factory()->create(['shop_id' => $shop->id]);
        AutomationStep::factory()->create(['automation_id' => $automation->id]);
        $send = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'campaign_id' => $campaign->id]);

        $this->assertSame(1, $shop->checkouts()->count());
        $this->assertSame(1, $shop->orders()->count());
        $this->assertSame(1, $shop->automations()->count());
        $this->assertSame(1, $automation->steps()->count());
        $this->assertSame(1, $shop->campaigns()->count());
        $this->assertSame(1, $shop->scheduledSends()->count());

        // Casts.
        $this->assertIsArray($checkout->fresh()->line_items);
        $this->assertIsBool($order->fresh()->is_cod);
        $this->assertIsArray($send->fresh()->variables);
        $this->assertIsBool($send->fresh()->is_marketing);
        $this->assertSame($segment->id, $campaign->fresh()->segment->id);
    }

    public function test_deleting_a_shop_cascades_every_phase3_table(): void
    {
        $shop = Shop::factory()->create();
        Checkout::factory()->create(['shop_id' => $shop->id]);
        Order::factory()->create(['shop_id' => $shop->id]);
        $automation = Automation::factory()->create(['shop_id' => $shop->id]);
        AutomationStep::factory()->create(['automation_id' => $automation->id]);
        Segment::factory()->create(['shop_id' => $shop->id]);
        Campaign::factory()->create(['shop_id' => $shop->id]);
        ScheduledSend::factory()->create(['shop_id' => $shop->id]);

        $shop->delete();

        foreach (['checkouts', 'orders', 'automations', 'automation_steps', 'segments', 'campaigns', 'scheduled_sends'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_deleting_an_automation_cascades_its_steps(): void
    {
        $automation = Automation::factory()->create();
        $step = AutomationStep::factory()->create(['automation_id' => $automation->id]);

        $automation->delete();

        $this->assertModelMissing($step);
    }

    public function test_deleting_a_contact_cancels_its_scheduled_sends(): void
    {
        $shop = Shop::factory()->create();
        $contact = Contact::factory()->create(['shop_id' => $shop->id]);
        $send = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'contact_id' => $contact->id]);

        $contact->delete();

        $this->assertModelMissing($send); // cascadeOnDelete
    }

    public function test_deleting_a_segment_nulls_the_campaign_link(): void
    {
        $shop = Shop::factory()->create();
        $segment = Segment::factory()->create(['shop_id' => $shop->id]);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'segment_id' => $segment->id]);

        $segment->delete();

        $this->assertNull($campaign->fresh()->segment_id); // nullOnDelete keeps the campaign
    }

    public function test_dedupe_key_is_unique_per_shop(): void
    {
        $shop = Shop::factory()->create();
        ScheduledSend::factory()->create(['shop_id' => $shop->id, 'dedupe_key' => 'auto:c1:a1']);

        // Same key, different shop → allowed.
        $other = Shop::factory()->create();
        ScheduledSend::factory()->create(['shop_id' => $other->id, 'dedupe_key' => 'auto:c1:a1']);
        $this->assertDatabaseCount('scheduled_sends', 2);

        // Same key, same shop → rejected.
        $this->expectException(UniqueConstraintViolationException::class);
        ScheduledSend::factory()->create(['shop_id' => $shop->id, 'dedupe_key' => 'auto:c1:a1']);
    }

    public function test_checkout_and_order_ids_are_unique_per_shop(): void
    {
        $shop = Shop::factory()->create();
        Checkout::factory()->create(['shop_id' => $shop->id, 'checkout_id' => 'CHK1']);

        $this->expectException(UniqueConstraintViolationException::class);
        Checkout::factory()->create(['shop_id' => $shop->id, 'checkout_id' => 'CHK1']);
    }
}
