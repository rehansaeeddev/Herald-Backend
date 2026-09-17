<?php

namespace Tests\Feature\Commerce;

use App\Enums\TemplateStatus;
use App\Models\Campaign;
use App\Models\Checkout;
use App\Models\Contact;
use App\Models\ScheduledSend;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use App\Services\Commerce\SendQueue;
use App\Services\WhatsApp\ConsentKeywords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SendQueueTest extends TestCase
{
    use RefreshDatabase;

    private function queue(): SendQueue
    {
        return app(SendQueue::class);
    }

    private function connectedShop(array $connection = []): Shop
    {
        $shop = Shop::factory()->create(['country_code' => 'PK', 'timezone' => 'Asia/Karachi']);
        WhatsappConnection::factory()->create(array_merge([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN',
            'access_token' => 'TOK', 'require_opt_in' => false, 'allow_utility' => true,
            'allow_marketing' => true, 'quiet_hours' => null,
        ], $connection));
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 't', 'language' => 'en_US',
            'category' => 'utility', 'status' => TemplateStatus::Approved,
        ]);

        return $shop;
    }

    private function queueSend(Shop $shop, array $overrides = []): ScheduledSend
    {
        return $shop->scheduledSends()->create(array_merge([
            'kind' => 'campaign_send',
            'is_marketing' => false,
            'wa_id' => '923001234567',
            'contact_name' => 'Ali',
            'phone' => '+923001234567',
            'template_name' => 't',
            'language' => 'en_US',
            'variables' => [],
            'run_at' => now()->subMinute(),
            'expires_at' => now()->addHours(24),
            'status' => 'pending',
            'attempts' => 0,
            'dedupe_key' => 'campaign:'.uniqid().':c',
        ], $overrides));
    }

    private function fakeSend(string $wamid = 'wamid.OK'): void
    {
        Http::fake(['*/messages' => Http::response(['messages' => [['id' => $wamid]]])]);
    }

    public function test_sends_a_due_row_and_records_the_message(): void
    {
        $shop = $this->connectedShop();
        $this->fakeSend();
        $send = $this->queueSend($shop);

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('sent', $send->status);
        $this->assertSame(1, $send->attempts);
        $this->assertNotNull($send->message_id);
        $this->assertDatabaseHas('messages', ['id' => $send->message_id, 'wa_message_id' => 'wamid.OK', 'status' => 'sent']);
        Http::assertSentCount(1);
    }

    public function test_drains_every_due_row(): void
    {
        $shop = $this->connectedShop();
        Http::fake(['*/messages' => Http::sequence()
            ->push(['messages' => [['id' => 'wamid.1']]])
            ->push(['messages' => [['id' => 'wamid.2']]])
            ->push(['messages' => [['id' => 'wamid.3']]])]);
        $this->queueSend($shop);
        $this->queueSend($shop);
        $this->queueSend($shop);

        $totals = $this->queue()->drain();

        $this->assertSame(3, $totals['sent']);
        $this->assertSame(3, $shop->scheduledSends()->where('status', 'sent')->count());
    }

    public function test_leaves_a_not_yet_due_row_alone(): void
    {
        $shop = $this->connectedShop();
        $future = $this->queueSend($shop, ['run_at' => now()->addHour()]);
        Http::preventStrayRequests();

        $this->queue()->drain();

        $future->refresh();
        $this->assertSame('pending', $future->status);
        $this->assertNull($future->claimed_at);
    }

    public function test_cancels_an_expired_row(): void
    {
        $shop = $this->connectedShop();
        $send = $this->queueSend($shop, ['expires_at' => now()->subMinute()]);
        Http::preventStrayRequests();

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('cancelled', $send->status);
        $this->assertSame('expired', $send->last_error);
    }

    public function test_cancels_a_recovery_send_when_the_cart_is_no_longer_open(): void
    {
        $shop = $this->connectedShop();
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'checkout_id' => 'CHK']);
        $send = $this->queueSend($shop, ['kind' => 'automation_send', 'dedupe_key' => 'auto:CHK:5']);
        Http::preventStrayRequests();

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('cancelled', $send->status);
        $this->assertSame('cart_recovered', $send->last_error);
    }

    public function test_recovery_send_stamps_the_checkout_contacted_at(): void
    {
        $shop = $this->connectedShop();
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'checkout_id' => 'CHK', 'status' => 'open', 'contacted_at' => null]);
        $this->fakeSend('wamid.R');
        $send = $this->queueSend($shop, ['kind' => 'automation_send', 'dedupe_key' => 'auto:CHK:5']);

        $this->queue()->drain();

        $this->assertSame('sent', $send->refresh()->status);
        $this->assertNotNull($checkout->refresh()->contacted_at);
    }

    public function test_cancels_a_marketing_send_without_a_subscribed_contact(): void
    {
        $shop = $this->connectedShop();
        $send = $this->queueSend($shop, ['is_marketing' => true, 'wa_id' => '923009999999']);
        Http::preventStrayRequests();

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('cancelled', $send->status);
        $this->assertSame('consent_withdrawn', $send->last_error);
    }

    public function test_postpones_when_the_connection_is_not_connected(): void
    {
        $shop = $this->connectedShop(['status' => 'disconnected']);
        $send = $this->queueSend($shop);
        Http::preventStrayRequests();

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('pending', $send->status);
        $this->assertNull($send->claimed_at);
        $this->assertSame('not_connected', $send->last_error);
        $this->assertSame(0, $send->attempts);
        $this->assertTrue($send->run_at->greaterThan(now()->addMinutes(10)));
    }

    public function test_postpones_when_the_connection_needs_reauth(): void
    {
        $shop = $this->connectedShop(['status' => 'reauth_required']);
        $send = $this->queueSend($shop);
        Http::preventStrayRequests();

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('pending', $send->status);
        $this->assertSame('reauth_required', $send->last_error);
    }

    public function test_postpones_to_the_end_of_quiet_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-17 02:00:00', 'UTC'));
        $shop = $this->connectedShop(['quiet_hours' => '22:00-08:00', 'timezone' => 'UTC']);
        $send = $this->queueSend($shop);
        Http::preventStrayRequests();

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('pending', $send->status);
        $this->assertSame('quiet_hours', $send->last_error);
        $this->assertSame('2026-09-17 08:00:00', $send->run_at->utc()->format('Y-m-d H:i:s'));
        Carbon::setTestNow();
    }

    public function test_retries_a_rate_limit_with_backoff(): void
    {
        $shop = $this->connectedShop();
        // 130429 is a rate limit → retryable.
        Http::fake(['*/messages' => Http::response(['error' => ['code' => 130429, 'message' => 'rate limited']], 429)]);
        $send = $this->queueSend($shop, ['attempts' => 0]);

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('pending', $send->status);
        $this->assertSame(1, $send->attempts);
        $this->assertSame('send_failed', $send->last_error);
        $this->assertSame('130429', $send->error_code);
        $this->assertNull($send->claimed_at);
        $this->assertTrue($send->run_at->greaterThan(now()->addMinutes(4)));
    }

    public function test_fails_once_the_backoff_schedule_is_exhausted(): void
    {
        $shop = $this->connectedShop();
        Http::fake(['*/messages' => Http::response(['error' => ['code' => 130429, 'message' => 'x']], 429)]);
        $send = $this->queueSend($shop, ['attempts' => 3]); // backoff has 3 steps

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('failed', $send->status);
        $this->assertSame(4, $send->attempts);
        $this->assertSame('send_failed', $send->last_error);
    }

    public function test_a_permanent_meta_error_fails_at_once(): void
    {
        $shop = $this->connectedShop();
        // 131026 (undeliverable) is permanent → fail immediately, no retry.
        Http::fake(['*/messages' => Http::response(['error' => ['code' => 131026, 'message' => 'undeliverable']], 400)]);
        $send = $this->queueSend($shop, ['attempts' => 0]);

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('failed', $send->status);
        $this->assertSame(1, $send->attempts);
        $this->assertSame('send_failed', $send->last_error);
        $this->assertSame('131026', $send->error_code);
    }

    public function test_an_ambiguous_timeout_fails_without_retry(): void
    {
        $shop = $this->connectedShop();
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $send = $this->queueSend($shop, ['attempts' => 0]);

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('failed', $send->status);
        $this->assertSame('ambiguous_timeout', $send->last_error);
        $this->assertSame(1, $send->attempts);
    }

    public function test_a_token_error_postpones_for_reauth(): void
    {
        $shop = $this->connectedShop();
        Http::fake(['*/messages' => Http::response(['error' => ['code' => 190, 'message' => 'expired']], 401)]);
        $send = $this->queueSend($shop);

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('pending', $send->status);
        $this->assertSame('reauth_required', $send->last_error);
    }

    public function test_a_stale_reclaim_of_a_sent_attempt_links_it_and_does_not_resend(): void
    {
        $shop = $this->connectedShop();
        $send = $this->queueSend($shop, ['attempts' => 0, 'wa_id' => '923001234567']);
        // A prior attempt that sent, but the worker crashed before recording it on the row.
        $contact = $shop->contacts()->create(['wa_id' => '923001234567']);
        $conversation = $shop->conversations()->create(['contact_id' => $contact->id, 'status' => 'open', 'last_message_at' => now()]);
        $prior = $shop->messages()->create([
            'conversation_id' => $conversation->id, 'client_message_id' => "ss:{$send->id}:0",
            'direction' => 'outbound', 'type' => 'template', 'template_name' => 't', 'status' => 'sending',
        ]);
        $prior->forceFill(['status' => 'sent', 'wa_message_id' => 'wamid.PRIOR'])->save();
        Http::preventStrayRequests();

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('sent', $send->status);
        $this->assertSame($prior->id, $send->message_id);
    }

    public function test_a_stale_reclaim_of_a_still_sending_attempt_is_ambiguous(): void
    {
        $shop = $this->connectedShop();
        $send = $this->queueSend($shop, ['attempts' => 0, 'wa_id' => '923001234567']);
        // Recorded but never confirmed — the crash case: outcome unknown.
        $contact = $shop->contacts()->create(['wa_id' => '923001234567']);
        $conversation = $shop->conversations()->create(['contact_id' => $contact->id, 'status' => 'open', 'last_message_at' => now()]);
        $shop->messages()->create([
            'conversation_id' => $conversation->id, 'client_message_id' => "ss:{$send->id}:0",
            'direction' => 'outbound', 'type' => 'template', 'template_name' => 't', 'status' => 'sending',
        ]);
        Http::preventStrayRequests();

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('failed', $send->status);
        $this->assertSame('ambiguous_timeout', $send->last_error);
    }

    public function test_cancel_pending_marketing_targets_the_contact_only(): void
    {
        $shop = $this->connectedShop();
        $contact = Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'consent_status' => 'subscribed']);
        $byId = $this->queueSend($shop, ['is_marketing' => true, 'contact_id' => $contact->id, 'wa_id' => '923001234567']);
        $byWa = $this->queueSend($shop, ['is_marketing' => true, 'contact_id' => null, 'wa_id' => '923001234567']);
        $utility = $this->queueSend($shop, ['is_marketing' => false, 'contact_id' => $contact->id]);
        $other = $this->queueSend($shop, ['is_marketing' => true, 'contact_id' => null, 'wa_id' => '923000000000']);

        $cancelled = $this->queue()->cancelPendingMarketing($shop, $contact);

        $this->assertSame(2, $cancelled);
        $this->assertSame('cancelled', $byId->refresh()->status);
        $this->assertSame('cancelled', $byWa->refresh()->status);
        $this->assertSame('pending', $utility->refresh()->status);
        $this->assertSame('pending', $other->refresh()->status);
    }

    public function test_opting_out_by_keyword_cancels_pending_marketing(): void
    {
        $shop = $this->connectedShop();
        $contact = Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'consent_status' => 'subscribed']);
        $conversation = $shop->conversations()->create(['contact_id' => $contact->id, 'status' => 'open', 'last_message_at' => now()]);
        $marketing = $this->queueSend($shop, ['is_marketing' => true, 'contact_id' => $contact->id, 'wa_id' => '923001234567']);
        $this->fakeSend('wamid.ACK');

        app(ConsentKeywords::class)->apply($shop, $conversation, $contact, $shop->whatsappConnection, 'STOP');

        $this->assertSame('unsubscribed', $contact->refresh()->consent_status);
        $this->assertSame('cancelled', $marketing->refresh()->status);
    }

    public function test_the_command_drains_the_queue(): void
    {
        $shop = $this->connectedShop();
        $this->fakeSend('wamid.C');
        $send = $this->queueSend($shop);

        $this->artisan('herald:process-scheduled-sends')->assertSuccessful();

        $this->assertSame('sent', $send->refresh()->status);
    }

    // ---- campaign lifecycle (item 33b) ---------------------------------------

    public function test_a_row_of_a_cancelled_campaign_is_cancelled(): void
    {
        $shop = $this->connectedShop();
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'status' => 'cancelled']);
        $send = $this->queueSend($shop, ['kind' => 'campaign_send', 'campaign_id' => $campaign->id, 'is_marketing' => false]);
        Http::preventStrayRequests();

        $this->queue()->drain();

        $send->refresh();
        $this->assertSame('cancelled', $send->status);
        $this->assertSame('campaign_cancelled', $send->last_error);
    }

    public function test_a_campaign_is_marked_sent_when_its_last_row_drains(): void
    {
        $shop = $this->connectedShop();
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'status' => 'sending']);
        $this->fakeSend('wamid.CC');
        $this->queueSend($shop, [
            'kind' => 'campaign_send', 'campaign_id' => $campaign->id, 'is_marketing' => false, 'wa_id' => '923001234567',
        ]);

        $this->queue()->drain();

        $this->assertSame('sent', $campaign->fresh()->status);
    }

    public function test_a_scheduled_campaign_flips_to_sending_on_its_first_row(): void
    {
        $shop = $this->connectedShop();
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'status' => 'scheduled']);
        $this->fakeSend('wamid.SS');
        $this->queueSend($shop, [
            'kind' => 'campaign_send', 'campaign_id' => $campaign->id, 'is_marketing' => false,
            'wa_id' => '923001111111', 'dedupe_key' => "campaign:{$campaign->id}:1",
        ]);
        // A second row still due later keeps the campaign from finishing.
        $this->queueSend($shop, [
            'kind' => 'campaign_send', 'campaign_id' => $campaign->id, 'is_marketing' => false,
            'wa_id' => '923002222222', 'run_at' => now()->addHour(), 'dedupe_key' => "campaign:{$campaign->id}:2",
        ]);

        $this->queue()->drain();

        // First row worked → scheduled became sending, but not yet sent.
        $this->assertSame('sending', $campaign->fresh()->status);
    }
}
