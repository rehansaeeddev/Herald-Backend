<?php

namespace Tests\Feature\Commerce;

use App\Enums\TemplateStatus;
use App\Jobs\EnqueueCampaignSends;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ScheduledSend;
use App\Models\Segment;
use App\Models\Shop;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class CampaignControllerTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function req(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->withToken($this->sessionToken())->json($method, "/api/herald/{$uri}", $body);
    }

    private function approvedTemplate(Shop $shop, string $name = 'seasonal_sale', string $language = 'en_US'): void
    {
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => $name, 'language' => $language,
            'category' => 'marketing', 'status' => TemplateStatus::Approved,
        ]);
    }

    private function subscriber(Shop $shop, array $attributes = []): Contact
    {
        return Contact::factory()->subscribed()->create(array_merge(['shop_id' => $shop->id], $attributes));
    }

    // ---- create / list / show ------------------------------------------------

    public function test_creates_a_draft(): void
    {
        $shop = $this->installedShop();
        $segment = Segment::factory()->create(['shop_id' => $shop->id]);

        $this->req('post', 'campaigns', [
            'name' => 'Eid sale',
            'segment_id' => $segment->id,
            'template_name' => 'seasonal_sale',
        ])
            ->assertCreated()
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('name', 'Eid sale')
            ->assertJsonPath('segment_id', $segment->id);

        $this->assertDatabaseHas('campaigns', [
            'shop_id' => $shop->id, 'name' => 'Eid sale', 'status' => 'draft', 'segment_id' => $segment->id,
        ]);
    }

    public function test_rejects_a_segment_from_another_shop(): void
    {
        $this->installedShop();
        $othersSegment = Segment::factory()->create(['shop_id' => Shop::factory()->create()->id]);

        $this->req('post', 'campaigns', ['name' => 'x', 'segment_id' => $othersSegment->id])
            ->assertStatus(422);
    }

    public function test_lists_campaigns_with_computed_counters(): void
    {
        $shop = $this->installedShop();
        $this->subscriber($shop);
        $this->subscriber($shop);
        Campaign::factory()->create(['shop_id' => $shop->id, 'name' => 'Newer', 'sent_count' => 999]);

        $this->req('get', 'campaigns')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            // Stored sent_count is ignored; it's computed from linked messages (none → 0).
            ->assertJsonPath('data.0.sent_count', 0)
            ->assertJsonPath('data.0.recipient_count', 2);
    }

    public function test_show_is_shop_scoped(): void
    {
        $this->installedShop();
        $othersCampaign = Campaign::factory()->create(['shop_id' => Shop::factory()->create()->id]);

        $this->req('get', "campaigns/{$othersCampaign->id}")->assertNotFound();
    }

    // ---- send now ------------------------------------------------------------

    public function test_send_enqueues_one_pending_row_per_subscriber(): void
    {
        Http::preventStrayRequests(); // the enqueue must never call WhatsApp
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $a = $this->subscriber($shop);
        $b = $this->subscriber($shop);
        $this->subscriber($shop, ['consent_status' => 'unsubscribed']); // skipped

        $campaign = Campaign::factory()->create(['shop_id' => $shop->id]);

        $this->req('post', "campaigns/{$campaign->id}/send", ['template_name' => 'seasonal_sale', 'language' => 'en_US'])
            ->assertOk()
            ->assertJsonPath('status', 'sending');

        $rows = ScheduledSend::where('campaign_id', $campaign->id)->get();
        $this->assertCount(2, $rows);

        $row = $rows->firstWhere('contact_id', $a->id);
        $this->assertSame('campaign_send', $row->kind);
        $this->assertTrue($row->is_marketing);
        $this->assertSame('pending', $row->status);
        $this->assertSame($shop->id, $row->shop_id);
        $this->assertSame("campaign:{$campaign->id}:{$a->id}", $row->dedupe_key);
        $this->assertSame($a->wa_id, $row->wa_id);
        $this->assertSame('seasonal_sale', $row->template_name);
        $this->assertSame('en_US', $row->language);
        $this->assertSame([], $row->variables);
        // run_at ~ now; expires_at = run_at + 24h (config default).
        $this->assertTrue($row->run_at->lessThanOrEqualTo(now()));
        $this->assertTrue($row->run_at->greaterThan(now()->subMinute()));
        $this->assertTrue($row->expires_at->equalTo($row->run_at->copy()->addHours(24)));

        $this->assertContains($b->id, $rows->pluck('contact_id')->all());
        $this->assertSame('sending', $campaign->fresh()->status);
        $this->assertNotNull($campaign->fresh()->sent_at);
    }

    public function test_send_is_idempotent_on_redispatch(): void
    {
        Http::preventStrayRequests();
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $this->subscriber($shop);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'template_name' => 'seasonal_sale']);

        $this->req('post', "campaigns/{$campaign->id}/send")->assertOk();
        $this->req('post', "campaigns/{$campaign->id}/send")->assertOk();

        // Re-running the fan-out never double-enqueues a recipient.
        $this->assertSame(1, ScheduledSend::where('campaign_id', $campaign->id)->count());
    }

    public function test_send_only_targets_segment_members(): void
    {
        Http::preventStrayRequests();
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $segment = Segment::factory()->create(['shop_id' => $shop->id, 'criteria' => ['min_orders' => 2]]);

        $in = $this->subscriber($shop, ['orders_count' => 5]);
        $this->subscriber($shop, ['orders_count' => 0]);              // below threshold
        $this->subscriber($shop, ['orders_count' => 9, 'consent_status' => 'unsubscribed']); // not subscribed

        $campaign = Campaign::factory()->create([
            'shop_id' => $shop->id, 'segment_id' => $segment->id, 'template_name' => 'seasonal_sale',
        ]);

        $this->req('post', "campaigns/{$campaign->id}/send")->assertOk();

        $rows = ScheduledSend::where('campaign_id', $campaign->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($in->id, $rows->first()->contact_id);
    }

    public function test_send_dispatches_the_fanout_job(): void
    {
        Queue::fake();
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'template_name' => 'seasonal_sale']);

        $this->req('post', "campaigns/{$campaign->id}/send")->assertOk();

        Queue::assertPushed(EnqueueCampaignSends::class, function (EnqueueCampaignSends $job) use ($campaign): bool {
            return $job->campaign->is($campaign) && $job->language === 'en_US';
        });
    }

    public function test_send_rejects_an_unapproved_template(): void
    {
        $shop = $this->installedShop();
        $this->subscriber($shop);
        // No approved template row for this name.
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'template_name' => 'not_approved']);

        $this->req('post', "campaigns/{$campaign->id}/send")
            ->assertStatus(422)
            ->assertJsonPath('code', 'template_not_approved');

        $this->assertSame(0, ScheduledSend::where('campaign_id', $campaign->id)->count());
        $this->assertSame('draft', $campaign->fresh()->status);
    }

    // ---- schedule ------------------------------------------------------------

    public function test_schedule_enqueues_with_run_at_equal_to_scheduled_at(): void
    {
        Http::preventStrayRequests();
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $this->subscriber($shop);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'template_name' => 'seasonal_sale']);

        $runAt = now()->addDays(2)->startOfSecond();

        $this->req('post', "campaigns/{$campaign->id}/schedule", ['scheduled_at' => $runAt->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('status', 'scheduled');

        $row = ScheduledSend::where('campaign_id', $campaign->id)->firstOrFail();
        $this->assertSame('pending', $row->status);
        $this->assertSame($runAt->toDateTimeString(), $row->run_at->toDateTimeString());
        $this->assertTrue($row->expires_at->equalTo($row->run_at->copy()->addHours(24)));

        $fresh = $campaign->fresh();
        $this->assertSame('scheduled', $fresh->status);
        $this->assertSame($runAt->toDateTimeString(), $fresh->scheduled_at->toDateTimeString());
    }

    public function test_schedule_rejects_a_past_time(): void
    {
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'template_name' => 'seasonal_sale']);

        $this->req('post', "campaigns/{$campaign->id}/schedule", ['scheduled_at' => now()->subHour()->toIso8601String()])
            ->assertStatus(422);
    }

    // ---- cancel --------------------------------------------------------------

    public function test_cancel_flips_pending_rows_and_the_campaign(): void
    {
        $shop = $this->installedShop();
        $campaign = Campaign::factory()->scheduled()->create(['shop_id' => $shop->id]);

        $pending = ScheduledSend::factory()->create([
            'shop_id' => $shop->id, 'campaign_id' => $campaign->id, 'status' => 'pending',
            'dedupe_key' => "campaign:{$campaign->id}:1",
        ]);
        $alreadySent = ScheduledSend::factory()->create([
            'shop_id' => $shop->id, 'campaign_id' => $campaign->id, 'status' => 'sent',
            'dedupe_key' => "campaign:{$campaign->id}:2",
        ]);

        $this->req('post', "campaigns/{$campaign->id}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertSame('sent', $alreadySent->fresh()->status); // sent rows are untouched
        $this->assertSame('cancelled', $campaign->fresh()->status);
    }

    // ---- delete --------------------------------------------------------------

    public function test_deletes_a_draft(): void
    {
        $shop = $this->installedShop();
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'status' => 'draft']);

        $this->req('delete', "campaigns/{$campaign->id}")->assertNoContent();

        $this->assertDatabaseMissing('campaigns', ['id' => $campaign->id]);
    }

    public function test_will_not_delete_a_non_draft(): void
    {
        $shop = $this->installedShop();
        $campaign = Campaign::factory()->scheduled()->create(['shop_id' => $shop->id]);

        $this->req('delete', "campaigns/{$campaign->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_a_draft');

        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id]);
    }

    // ---- counters ------------------------------------------------------------

    public function test_counters_are_computed_from_linked_messages(): void
    {
        $shop = $this->installedShop();
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id]);

        // Recipient 1: message read (counts as sent + delivered) and then replied.
        $c1 = $this->subscriber($shop);
        $conv1 = Conversation::factory()->create(['shop_id' => $shop->id, 'contact_id' => $c1->id]);
        $out1 = Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $conv1->id, 'direction' => 'outbound', 'status' => 'read',
        ]);
        $this->linkSend($shop, $campaign, $c1, $out1);
        Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $conv1->id, 'direction' => 'inbound', 'status' => 'received',
        ]);

        // Recipient 2: message sent but not delivered, no reply.
        $c2 = $this->subscriber($shop);
        $conv2 = Conversation::factory()->create(['shop_id' => $shop->id, 'contact_id' => $c2->id]);
        $out2 = Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $conv2->id, 'direction' => 'outbound', 'status' => 'sent',
        ]);
        $this->linkSend($shop, $campaign, $c2, $out2);

        $this->req('get', "campaigns/{$campaign->id}")
            ->assertOk()
            ->assertJsonPath('sent_count', 2)      // read + sent
            ->assertJsonPath('delivered_count', 1) // read
            ->assertJsonPath('replied_count', 1);  // conv1 replied after our message
    }

    /** A campaign_send whose worker run already produced a message. */
    private function linkSend(Shop $shop, Campaign $campaign, Contact $contact, Message $message): ScheduledSend
    {
        return $shop->scheduledSends()->create([
            'kind' => 'campaign_send',
            'is_marketing' => true,
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'message_id' => $message->id,
            'wa_id' => $contact->wa_id,
            'template_name' => 'seasonal_sale',
            'language' => 'en_US',
            'variables' => [],
            'run_at' => now()->subDay(),
            'status' => 'sent',
            'dedupe_key' => "campaign:{$campaign->id}:{$contact->id}",
        ]);
    }
}
