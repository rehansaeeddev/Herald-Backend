<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\ArchiveWhatsAppMedia;
use App\Jobs\AutoReplyToConversation;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProcessWhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function connectedShop(string $phoneNumberId = 'PN'): Shop
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => $phoneNumberId,
        ]);

        return $shop;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function process(array $payload): void
    {
        (new ProcessWhatsAppWebhook($payload))->handle();
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function inbound(string $phoneNumberId, array $message): array
    {
        return ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => $phoneNumberId],
            'contacts' => [['profile' => ['name' => 'Ali'], 'wa_id' => $message['from'] ?? '92300']],
            'messages' => [$message],
        ]]]]]];
    }

    private function statuses(string $phoneNumberId, string $wamid, string $status): array
    {
        return ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => $phoneNumberId],
            'statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string) now()->timestamp]],
        ]]]]]];
    }

    public function test_unknown_number_is_dropped(): void
    {
        $this->process($this->inbound('UNKNOWN', [
            'from' => '92300', 'id' => 'wamid.X', 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => 'hi'],
        ]));

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('contacts', 0);
    }

    public function test_same_message_delivered_twice_creates_one_row(): void
    {
        $shop = $this->connectedShop();
        $payload = $this->inbound('PN', [
            'from' => '92300', 'id' => 'wamid.DUP', 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => 'twice'],
        ]);

        $this->process($payload);
        $this->process($payload);

        $this->assertSame(1, Message::where('shop_id', $shop->id)->count());
    }

    public function test_inbound_sets_unread_preview_and_the_24h_window(): void
    {
        $shop = $this->connectedShop();
        $ts = now()->subMinutes(5);

        $this->process($this->inbound('PN', [
            'from' => '92300', 'id' => 'wamid.W', 'timestamp' => (string) $ts->timestamp,
            'type' => 'text', 'text' => ['body' => 'window test'],
        ]));

        $conversation = Conversation::where('shop_id', $shop->id)->firstOrFail();
        $this->assertTrue($conversation->unread);
        $this->assertSame('window test', $conversation->last_message_preview);
        $this->assertEqualsWithDelta($ts->copy()->addDay()->timestamp, $conversation->window_expires_at->timestamp, 2);
    }

    public function test_media_message_stores_media_fields_and_queues_the_archive(): void
    {
        Queue::fake();
        $shop = $this->connectedShop();

        $this->process($this->inbound('PN', [
            'from' => '92300', 'id' => 'wamid.IMG', 'timestamp' => (string) now()->timestamp,
            'type' => 'image', 'image' => ['id' => 'MEDIA_1', 'mime_type' => 'image/jpeg', 'caption' => 'a pic'],
        ]));

        $message = Message::where('shop_id', $shop->id)->firstOrFail();
        $this->assertSame('image', $message->type);
        $this->assertSame('MEDIA_1', $message->media_id);
        $this->assertSame('image/jpeg', $message->media_mime);
        $this->assertSame('image', $message->media_type);
        $this->assertSame('a pic', $message->body);
        // Archived from Meta before it ages out, not on first view (item 53).
        $this->assertSame('pending', $message->media_status);
        Queue::assertPushed(ArchiveWhatsAppMedia::class, fn ($job) => $job->messageId === $message->id);
    }

    public function test_text_message_queues_no_archive_and_has_no_media_status(): void
    {
        Queue::fake();
        $shop = $this->connectedShop();

        $this->process($this->inbound('PN', [
            'from' => '92300', 'id' => 'wamid.TXT', 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => 'hello'],
        ]));

        $this->assertNull(Message::where('shop_id', $shop->id)->firstOrFail()->media_status);
        Queue::assertNotPushed(ArchiveWhatsAppMedia::class);
    }

    public function test_auto_mode_dispatches_an_auto_reply_for_a_text_inbound(): void
    {
        Queue::fake();
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN',
            'ai_mode' => 'auto', 'ai_away' => true,
        ]);

        $this->process($this->inbound('PN', [
            'from' => '92300', 'id' => 'wamid.Q', 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => 'where is my order?'],
        ]));

        Queue::assertPushed(AutoReplyToConversation::class);
    }

    public function test_suggest_mode_does_not_dispatch_an_auto_reply(): void
    {
        Queue::fake();
        $this->connectedShop(); // default ai_mode = suggest

        $this->process($this->inbound('PN', [
            'from' => '92300', 'id' => 'wamid.Q', 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => 'where is my order?'],
        ]));

        Queue::assertNotPushed(AutoReplyToConversation::class);
    }

    public function test_a_handled_consent_keyword_does_not_dispatch_an_auto_reply(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.C']]])]);
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN',
            'ai_mode' => 'auto', 'ai_away' => true,
        ]);
        // Subscribed, so STOP is an actual consent change → the keyword handles it.
        Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '92300', 'consent_status' => 'subscribed']);

        $this->process($this->inbound('PN', [
            'from' => '92300', 'id' => 'wamid.STOP', 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => 'STOP'],
        ]));

        Queue::assertNotPushed(AutoReplyToConversation::class);
    }

    public function test_a_multi_entry_payload_routes_each_change(): void
    {
        $shopA = $this->connectedShop('PN_A');
        $shopB = $this->connectedShop('PN_B');

        $payload = ['entry' => [
            ['changes' => [['value' => [
                'metadata' => ['phone_number_id' => 'PN_A'],
                'contacts' => [['profile' => ['name' => 'A'], 'wa_id' => '111']],
                'messages' => [['from' => '111', 'id' => 'wamid.A', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'to A']]],
            ]]]],
            ['changes' => [['value' => [
                'metadata' => ['phone_number_id' => 'PN_B'],
                'contacts' => [['profile' => ['name' => 'B'], 'wa_id' => '222']],
                'messages' => [['from' => '222', 'id' => 'wamid.B', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'to B']]],
            ]]]],
        ]];

        $this->process($payload);

        $this->assertDatabaseHas('messages', ['shop_id' => $shopA->id, 'wa_message_id' => 'wamid.A']);
        $this->assertDatabaseHas('messages', ['shop_id' => $shopB->id, 'wa_message_id' => 'wamid.B']);
    }

    public function test_status_only_moves_forward(): void
    {
        $shop = $this->connectedShop();
        $message = Message::factory()->create([
            'shop_id' => $shop->id, 'wa_message_id' => 'wamid.OUT', 'direction' => 'outbound', 'status' => 'sent',
        ]);

        $this->process($this->statuses('PN', 'wamid.OUT', 'read'));
        $this->assertSame('read', $message->fresh()->status);

        // A late "delivered" must not downgrade it.
        $this->process($this->statuses('PN', 'wamid.OUT', 'delivered'));
        $this->assertSame('read', $message->fresh()->status);
    }

    public function test_failed_status_stores_the_error(): void
    {
        $shop = $this->connectedShop();
        $message = Message::factory()->create([
            'shop_id' => $shop->id, 'wa_message_id' => 'wamid.FAIL', 'direction' => 'outbound', 'status' => 'sent',
        ]);

        $this->process(['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => 'PN'],
            'statuses' => [['id' => 'wamid.FAIL', 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]],
        ]]]]]]);

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertStringContainsString('131026', (string) $message->error_reason);
    }

    public function test_status_for_an_unstored_wamid_releases_the_job_to_retry(): void
    {
        $this->connectedShop('PN');

        $job = new ProcessWhatsAppWebhook($this->statuses('PN', 'wamid.MISSING', 'delivered'));
        $queueJob = \Mockery::mock(Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('release')->once();
        $job->setJob($queueJob);

        $job->handle();
    }
}
