<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\ArchiveWhatsAppMedia;
use App\Models\Message;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.app_secret' => 'APP_SECRET', 'whatsapp.verify_token' => 'VERIFY_ME']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postSigned(array $payload, ?string $secret = 'APP_SECRET', bool $withSignature = true): TestResponse
    {
        $body = (string) json_encode($payload);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        if ($withSignature) {
            $headers['X-Hub-Signature-256'] = 'sha256='.hash_hmac('sha256', $body, (string) $secret);
        }

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    public function test_challenge_succeeds_with_matching_verify_token(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=VERIFY_ME&hub.challenge=1234567')
            ->assertOk()
            ->assertSee('1234567');
    }

    public function test_challenge_fails_with_wrong_verify_token(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=WRONG&hub.challenge=1234567')
            ->assertStatus(403);
    }

    public function test_post_rejects_a_bad_signature(): void
    {
        $body = (string) json_encode(['entry' => []]);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars([
            'X-Hub-Signature-256' => 'sha256=deadbeef', 'Content-Type' => 'application/json',
        ]), $body)->assertStatus(403);
    }

    public function test_post_rejects_a_missing_signature(): void
    {
        $this->postSigned(['entry' => []], withSignature: false)->assertStatus(403);
    }

    public function test_post_fails_closed_when_the_secret_is_absent(): void
    {
        config(['whatsapp.app_secret' => null]);

        // Even a "signed" request is rejected when no secret is configured.
        $this->postSigned(['entry' => []])->assertStatus(403);
    }

    public function test_valid_post_returns_200_and_saves_the_inbound_message(): void
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN',
        ]);

        $payload = ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => 'PN'],
            'contacts' => [['profile' => ['name' => 'Ali'], 'wa_id' => '923001112233']],
            'messages' => [[
                'from' => '923001112233', 'id' => 'wamid.A', 'timestamp' => (string) now()->timestamp,
                'type' => 'text', 'text' => ['body' => 'Hello'],
            ]],
        ]]]]]];

        $this->postSigned($payload)->assertOk();

        $this->assertDatabaseHas('messages', [
            'shop_id' => $shop->id, 'wa_message_id' => 'wamid.A', 'direction' => 'inbound',
        ]);
    }

    /**
     * Wrap a single inbound message in Meta's webhook envelope for the connected
     * number, so each test only spells out the message it cares about.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function inbound(array $message, string $waId = '923001112233'): array
    {
        return ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => 'PN'],
            'contacts' => [['profile' => ['name' => 'Ali'], 'wa_id' => $waId]],
            'messages' => [$message + ['from' => $waId, 'timestamp' => (string) now()->timestamp]],
        ]]]]]];
    }

    private function connectedShop(): Shop
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN',
        ]);

        return $shop;
    }

    public function test_it_flags_a_voice_note(): void
    {
        // The archive download is exercised elsewhere; here we only care about parsing.
        Bus::fake([ArchiveWhatsAppMedia::class]);
        $shop = $this->connectedShop();

        $this->postSigned($this->inbound([
            'id' => 'wamid.voice', 'type' => 'audio',
            'audio' => ['id' => 'MEDIA_1', 'mime_type' => 'audio/ogg', 'voice' => true],
        ]))->assertOk();

        $this->assertDatabaseHas('messages', [
            'wa_message_id' => 'wamid.voice', 'type' => 'audio', 'media_id' => 'MEDIA_1',
            'is_voice' => true, 'media_status' => 'pending',
        ]);
        Bus::assertDispatched(ArchiveWhatsAppMedia::class);
    }

    public function test_an_uploaded_audio_file_is_not_a_voice_note(): void
    {
        Bus::fake([ArchiveWhatsAppMedia::class]);
        $shop = $this->connectedShop();

        $this->postSigned($this->inbound([
            'id' => 'wamid.mp3', 'type' => 'audio',
            'audio' => ['id' => 'MEDIA_2', 'mime_type' => 'audio/mpeg'],
        ]))->assertOk();

        $this->assertDatabaseHas('messages', [
            'wa_message_id' => 'wamid.mp3', 'type' => 'audio', 'is_voice' => false,
        ]);
    }

    public function test_it_captures_a_document_filename(): void
    {
        Bus::fake([ArchiveWhatsAppMedia::class]);
        $shop = $this->connectedShop();

        $this->postSigned($this->inbound([
            'id' => 'wamid.doc', 'type' => 'document',
            'document' => ['id' => 'MEDIA_3', 'mime_type' => 'application/pdf', 'filename' => 'invoice-42.pdf'],
        ]))->assertOk();

        $this->assertDatabaseHas('messages', [
            'wa_message_id' => 'wamid.doc', 'type' => 'document',
            'media_filename' => 'invoice-42.pdf', 'media_status' => 'pending',
        ]);
    }

    public function test_a_reaction_is_attached_to_its_target_message(): void
    {
        $shop = $this->connectedShop();

        // A prior message to react to.
        $this->postSigned($this->inbound([
            'id' => 'wamid.target', 'type' => 'text', 'text' => ['body' => 'Order status?'],
        ]))->assertOk();

        $this->postSigned($this->inbound([
            'id' => 'wamid.react', 'type' => 'reaction',
            'reaction' => ['message_id' => 'wamid.target', 'emoji' => '👍'],
        ]))->assertOk();

        // The emoji lands on the target — not as a standalone row.
        $this->assertDatabaseHas('messages', ['wa_message_id' => 'wamid.target', 'reaction_emoji' => '👍']);
        $this->assertDatabaseMissing('messages', ['type' => 'reaction']);
        $this->assertDatabaseHas('conversations', ['last_message_preview' => 'Reacted 👍']);
    }

    public function test_a_removed_reaction_is_cleared(): void
    {
        $shop = $this->connectedShop();

        $this->postSigned($this->inbound([
            'id' => 'wamid.target', 'type' => 'text', 'text' => ['body' => 'Hi'],
        ]))->assertOk();
        $this->postSigned($this->inbound([
            'id' => 'wamid.r1', 'type' => 'reaction',
            'reaction' => ['message_id' => 'wamid.target', 'emoji' => '❤️'],
        ]))->assertOk();
        // Meta sends an empty emoji when the customer removes the reaction.
        $this->postSigned($this->inbound([
            'id' => 'wamid.r2', 'type' => 'reaction',
            'reaction' => ['message_id' => 'wamid.target', 'emoji' => ''],
        ]))->assertOk();

        $this->assertDatabaseHas('messages', ['wa_message_id' => 'wamid.target', 'reaction_emoji' => null]);
    }

    public function test_a_reaction_to_an_unknown_message_is_dropped(): void
    {
        $shop = $this->connectedShop();

        $this->postSigned($this->inbound([
            'id' => 'wamid.orphan', 'type' => 'reaction',
            'reaction' => ['message_id' => 'wamid.never-seen', 'emoji' => '👍'],
        ]))->assertOk();

        // Nothing to attach to → no rows created at all.
        $this->assertDatabaseMissing('messages', ['type' => 'reaction']);
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_it_captures_a_shared_location(): void
    {
        $shop = $this->connectedShop();

        $this->postSigned($this->inbound([
            'id' => 'wamid.loc', 'type' => 'location',
            'location' => ['latitude' => 24.86, 'longitude' => 67.0, 'name' => 'Empress Market', 'address' => 'Saddar, Karachi'],
        ]))->assertOk();

        $message = Message::where('wa_message_id', 'wamid.loc')->firstOrFail();
        $this->assertSame('location', $message->type);
        // JSON round-trips numbers loosely (67.0 → 67), so compare by value.
        $this->assertEquals(24.86, $message->payload['latitude']);
        $this->assertEquals(67.0, $message->payload['longitude']);
        $this->assertSame('Empress Market', $message->payload['name']);
        $this->assertSame('Saddar, Karachi', $message->payload['address']);
        $this->assertDatabaseHas('conversations', ['last_message_preview' => '📍 Empress Market']);
    }

    public function test_a_location_without_a_label_previews_generically(): void
    {
        $shop = $this->connectedShop();

        $this->postSigned($this->inbound([
            'id' => 'wamid.pin', 'type' => 'location',
            'location' => ['latitude' => 24.86, 'longitude' => 67.0],
        ]))->assertOk();

        $message = Message::where('wa_message_id', 'wamid.pin')->firstOrFail();
        $this->assertArrayNotHasKey('name', $message->payload);
        $this->assertDatabaseHas('conversations', ['last_message_preview' => '📍 Location']);
    }

    public function test_it_captures_contact_cards(): void
    {
        $shop = $this->connectedShop();

        $this->postSigned($this->inbound([
            'id' => 'wamid.card', 'type' => 'contacts',
            'contacts' => [[
                'name' => ['formatted_name' => 'Sara Khan'],
                'phones' => [['phone' => '+92 300 1234567', 'wa_id' => '923001234567']],
            ]],
        ]))->assertOk();

        $message = Message::where('wa_message_id', 'wamid.card')->firstOrFail();
        $this->assertSame('contacts', $message->type);
        $cards = $message->payload['contacts'];
        $this->assertCount(1, $cards);
        $this->assertSame('Sara Khan', $cards[0]['name']);
        $this->assertSame('+92 300 1234567', $cards[0]['phones'][0]['phone']);
        $this->assertSame('923001234567', $cards[0]['phones'][0]['wa_id']);
        $this->assertDatabaseHas('conversations', ['last_message_preview' => '👤 Sara Khan']);
    }
}
