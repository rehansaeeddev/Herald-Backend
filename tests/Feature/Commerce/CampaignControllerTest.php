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
use Illuminate\Support\Carbon;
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

    /** An approved template with NO variables/media — sendable by a campaign. */
    private function approvedTemplate(Shop $shop, string $name = 'seasonal_sale', string $language = 'en_US'): void
    {
        $body = 'Big sale this weekend — come visit us!';
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => $name, 'language' => $language,
            'category' => 'marketing', 'status' => TemplateStatus::Approved,
            'body' => $body,
            'components' => [['type' => 'BODY', 'text' => $body]],
        ]);
    }

    /** An approved template whose body has two named variables to map. */
    private function variableTemplate(Shop $shop, string $name = 'with_vars', string $language = 'en_US'): void
    {
        $body = 'Hi {{first_name}}, your code is {{code}}';
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => $name, 'language' => $language,
            'category' => 'marketing', 'status' => TemplateStatus::Approved,
            'body' => $body, 'components' => [['type' => 'BODY', 'text' => $body]],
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

    public function test_list_is_light_and_omits_per_row_counters(): void
    {
        $shop = $this->installedShop();
        $this->subscriber($shop);
        Campaign::factory()->create(['shop_id' => $shop->id, 'name' => 'Newer']);

        // The list skips the live segment count + stats per row (item 33b) — those
        // are on show() only — so those keys are absent here.
        $this->req('get', 'campaigns')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Newer')
            ->assertJsonMissingPath('data.0.recipient_count')
            ->assertJsonMissingPath('data.0.sent_count');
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

    public function test_send_cannot_be_run_twice(): void
    {
        Http::preventStrayRequests();
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $this->subscriber($shop);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'template_name' => 'seasonal_sale']);

        $this->req('post', "campaigns/{$campaign->id}/send")->assertOk();
        // Already sending — the state guard rejects a second send (item 33b).
        $this->req('post', "campaigns/{$campaign->id}/send")
            ->assertStatus(422)
            ->assertJsonPath('code', 'campaign_not_draft');

        // And no recipient was ever double-enqueued (job-level dedupe covers re-runs).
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

    public function test_will_not_delete_a_scheduled_campaign(): void
    {
        $shop = $this->installedShop();
        $campaign = Campaign::factory()->scheduled()->create(['shop_id' => $shop->id]);

        $this->req('delete', "campaigns/{$campaign->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'campaign_not_deletable')
            // Message is resolved from lang/en/errors.php by code (not the raw key).
            ->assertJsonPath('message', __('errors.campaign_not_deletable'));

        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id]);
    }

    public function test_deletes_a_cancelled_campaign(): void
    {
        $shop = $this->installedShop();
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'status' => 'cancelled']);

        $this->req('delete', "campaigns/{$campaign->id}")->assertNoContent();

        $this->assertDatabaseMissing('campaigns', ['id' => $campaign->id]);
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

    // ---- state guards / variables / language (item 33b) ----------------------

    public function test_send_rejects_a_campaign_that_is_no_longer_draftable(): void
    {
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'status' => 'sent', 'template_name' => 'seasonal_sale']);

        $this->req('post', "campaigns/{$campaign->id}/send")
            ->assertStatus(422)
            ->assertJsonPath('code', 'campaign_not_draft');
    }

    public function test_send_without_a_mapping_asks_to_fill_the_variables(): void
    {
        $shop = $this->installedShop();
        $this->subscriber($shop);
        $this->variableTemplate($shop); // body has {{first_name}} and {{code}}
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'template_name' => 'with_vars']);

        // No mapping supplied → both variables are reported as unmapped (item 33c).
        $this->req('post', "campaigns/{$campaign->id}/send")
            ->assertStatus(422)
            ->assertJsonPath('code', 'campaign_variables_unmapped')
            ->assertJsonPath('message', __('errors.campaign_variables_unmapped', ['vars' => 'first_name, code']));

        $this->assertSame('draft', $campaign->fresh()->status);
        $this->assertSame(0, ScheduledSend::where('campaign_id', $campaign->id)->count());
    }

    public function test_send_blocks_a_media_header_template(): void
    {
        $shop = $this->installedShop();
        $this->subscriber($shop);
        // An image header can't be filled per recipient yet (header-authoring item).
        $body = 'Your order update.';
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 'with_image', 'language' => 'en_US',
            'category' => 'marketing', 'status' => TemplateStatus::Approved,
            'body' => $body,
            'components' => [
                ['type' => 'HEADER', 'format' => 'IMAGE'],
                ['type' => 'BODY', 'text' => $body],
            ],
        ]);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'template_name' => 'with_image']);

        $this->req('post', "campaigns/{$campaign->id}/send")
            ->assertStatus(422)
            ->assertJsonPath('code', 'template_needs_variables');

        $this->assertSame(0, ScheduledSend::where('campaign_id', $campaign->id)->count());
    }

    public function test_send_maps_variables_per_recipient(): void
    {
        Http::preventStrayRequests();
        $shop = $this->installedShop();
        $this->variableTemplate($shop); // Hi {{first_name}}, your code is {{code}}
        $named = $this->subscriber($shop, ['name' => 'Ali Ahmed']);
        $nameless = $this->subscriber($shop, ['name' => null]);

        $campaign = Campaign::factory()->create(['shop_id' => $shop->id]);

        $this->req('post', "campaigns/{$campaign->id}/send", [
            'template_name' => 'with_vars',
            'language' => 'en_US',
            'template_variables' => [
                'first_name' => ['source' => 'contact_field', 'field' => 'first_name'],
                'code' => ['source' => 'fixed', 'value' => 'EID20'],
            ],
            'fallback' => 'there',
        ])->assertOk()->assertJsonPath('status', 'sending');

        // Resolved per recipient, in body order [first_name, code].
        $rows = ScheduledSend::where('campaign_id', $campaign->id)->get();
        $this->assertSame(['Ali', 'EID20'], $rows->firstWhere('contact_id', $named->id)->variables);
        $this->assertSame(['there', 'EID20'], $rows->firstWhere('contact_id', $nameless->id)->variables);

        // And the mapping is persisted so the detail page can show it.
        $fresh = $campaign->fresh();
        $this->assertSame('first_name', $fresh->template_variables['first_name']['field']);
        $this->assertSame('there', $fresh->variable_fallback);
    }

    public function test_send_rejects_a_fixed_value_that_breaks_whatsapp_rules(): void
    {
        $shop = $this->installedShop();
        $this->subscriber($shop);
        $this->variableTemplate($shop);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id]);

        $this->req('post', "campaigns/{$campaign->id}/send", [
            'template_name' => 'with_vars',
            'template_variables' => [
                'first_name' => ['source' => 'contact_field', 'field' => 'first_name'],
                'code' => ['source' => 'fixed', 'value' => "LINE1\nLINE2"],
            ],
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'campaign_fixed_value_invalid')
            ->assertJsonPath('message', __('errors.campaign_fixed_value_invalid', ['variable' => 'code', 'problems' => 'line breaks']));

        $this->assertSame('draft', $campaign->fresh()->status);
        $this->assertSame(0, ScheduledSend::where('campaign_id', $campaign->id)->count());
    }

    public function test_show_returns_the_saved_mapping(): void
    {
        $shop = $this->installedShop();
        $campaign = Campaign::factory()->create([
            'shop_id' => $shop->id,
            'status' => 'sent',
            'template_name' => 'winback_offer',
            'template_variables' => [
                'first_name' => ['source' => 'contact_field', 'field' => 'first_name'],
                'discount' => ['source' => 'fixed', 'value' => 'EID20'],
            ],
            'variable_fallback' => 'there',
        ]);

        $this->req('get', "campaigns/{$campaign->id}")
            ->assertOk()
            ->assertJsonPath('template_variables.first_name.field', 'first_name')
            ->assertJsonPath('template_variables.discount.value', 'EID20')
            ->assertJsonPath('variable_fallback', 'there');
    }

    public function test_reschedule_moves_pending_rows_without_reenqueue(): void
    {
        Queue::fake();
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $campaign = Campaign::factory()->scheduled()->create(['shop_id' => $shop->id, 'template_name' => 'seasonal_sale']);
        $row = ScheduledSend::factory()->create([
            'shop_id' => $shop->id, 'campaign_id' => $campaign->id, 'status' => 'pending',
            'run_at' => now()->addDay(), 'dedupe_key' => "campaign:{$campaign->id}:1",
        ]);

        $newTime = now()->addDays(5)->startOfSecond();
        $this->req('post', "campaigns/{$campaign->id}/schedule", ['scheduled_at' => $newTime->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('status', 'scheduled');

        $this->assertSame($newTime->toDateTimeString(), $row->fresh()->run_at->toDateTimeString());
        Queue::assertNotPushed(EnqueueCampaignSends::class); // moved in place, not re-enqueued
    }

    public function test_send_now_on_a_scheduled_campaign_brings_rows_forward(): void
    {
        Queue::fake();
        $shop = $this->installedShop();
        $this->approvedTemplate($shop);
        $campaign = Campaign::factory()->scheduled()->create(['shop_id' => $shop->id, 'template_name' => 'seasonal_sale']);
        $row = ScheduledSend::factory()->create([
            'shop_id' => $shop->id, 'campaign_id' => $campaign->id, 'status' => 'pending',
            'run_at' => now()->addDays(3), 'dedupe_key' => "campaign:{$campaign->id}:1",
        ]);

        $this->req('post', "campaigns/{$campaign->id}/send")
            ->assertOk()
            ->assertJsonPath('status', 'sending');

        $this->assertTrue($row->fresh()->run_at->lessThanOrEqualTo(now()));
        Queue::assertNotPushed(EnqueueCampaignSends::class);
    }

    public function test_language_is_saved_on_create_and_used_on_send(): void
    {
        Http::preventStrayRequests();
        $shop = $this->installedShop();
        $this->approvedTemplate($shop, 'seasonal_sale', 'es_ES');
        $this->subscriber($shop);

        $id = $this->req('post', 'campaigns', ['name' => 'Hola', 'template_name' => 'seasonal_sale', 'language' => 'es_ES'])
            ->assertCreated()
            ->assertJsonPath('template_language', 'es_ES')
            ->json('id');

        $this->req('post', "campaigns/{$id}/send")
            ->assertOk()
            ->assertJsonPath('template_language', 'es_ES');

        $this->assertSame('es_ES', ScheduledSend::where('campaign_id', $id)->firstOrFail()->language);
    }

    public function test_metrics_reports_sent_and_read_rate_for_the_last_30_days(): void
    {
        $shop = $this->installedShop();
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id]);

        $this->campaignMessage($shop, $campaign, 'read');      // delivered + read
        $this->campaignMessage($shop, $campaign, 'read');      // delivered + read
        $this->campaignMessage($shop, $campaign, 'delivered'); // delivered, unread
        $this->campaignMessage($shop, $campaign, 'sent');      // sent, not delivered
        $this->campaignMessage($shop, $campaign, 'failed');    // not a send
        $this->campaignMessage($shop, $campaign, 'read', now()->subDays(40)); // out of window

        // sent = 4 (read+read+delivered+sent); delivered = 3; read = 2 → 67%.
        $this->req('get', 'campaigns/metrics')
            ->assertOk()
            ->assertJsonPath('messages_sent', 4)
            ->assertJsonPath('read_rate', 67)
            ->assertJsonPath('range_days', 30);
    }

    /** A campaign_send linked to an outbound message of a given status/time. */
    private function campaignMessage(Shop $shop, Campaign $campaign, string $status, ?Carbon $at = null): void
    {
        $contact = $this->subscriber($shop);
        $conv = Conversation::factory()->create(['shop_id' => $shop->id, 'contact_id' => $contact->id]);
        $message = Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $conv->id,
            'direction' => 'outbound', 'status' => $status, 'created_at' => $at ?? now(),
        ]);
        $this->linkSend($shop, $campaign, $contact, $message);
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
