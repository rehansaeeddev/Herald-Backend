<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class InboxWriteTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    private const MESSAGES = 'https://graph.facebook.com/v26.0/PN/messages';

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        $this->shop = $this->installedShop(['country_code' => 'PK']);
    }

    private function connect(): WhatsappConnection
    {
        return WhatsappConnection::factory()->create([
            'shop_id' => $this->shop->id, 'status' => 'connected', 'phone_number_id' => 'PN', 'access_token' => 'TOKEN',
        ]);
    }

    private function conversation(array $overrides = [], array $contact = []): Conversation
    {
        $contactModel = Contact::factory()->create(array_merge(['shop_id' => $this->shop->id], $contact));

        return Conversation::factory()->create(array_merge(
            ['shop_id' => $this->shop->id, 'contact_id' => $contactModel->id],
            $overrides,
        ));
    }

    public function test_start_normalizes_the_number_and_opens_a_conversation(): void
    {
        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/conversations', ['wa_id' => '0300 1234567', 'name' => 'Ali'])
            ->assertStatus(201)
            ->assertJsonPath('conversation.status', 'open');

        // 0300… parsed with PK region -> 92300…, and consent is untouched.
        $this->assertDatabaseHas('contacts', [
            'shop_id' => $this->shop->id, 'wa_id' => '923001234567', 'consent_status' => 'none',
        ]);
    }

    public function test_start_reuses_and_reopens_the_contacts_conversation(): void
    {
        $contact = Contact::factory()->create(['shop_id' => $this->shop->id, 'wa_id' => '923001234567']);
        $closed = Conversation::factory()->create(['shop_id' => $this->shop->id, 'contact_id' => $contact->id, 'status' => 'closed']);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/conversations', ['wa_id' => '03001234567'])
            ->assertStatus(201)
            ->assertJsonPath('conversation.id', $closed->id)
            ->assertJsonPath('conversation.status', 'open');

        $this->assertSame(1, Conversation::where('shop_id', $this->shop->id)->count());
    }

    public function test_start_without_a_country_requires_an_international_number(): void
    {
        Shop::query()->whereKey($this->shop->id)->update(['country_code' => null]);
        // The lazy fetch calls Shopify; return no country.
        Http::fake([$this->graphqlUrl() => Http::response(['data' => ['shop' => [
            'name' => 'T', 'currencyCode' => 'PKR', 'ianaTimezone' => 'Asia/Karachi', 'billingAddress' => null,
        ]]])]);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/conversations', ['wa_id' => '03001234567'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'country_code_required');
    }

    public function test_mark_read_flips_inbound_and_sends_one_receipt_for_the_latest(): void
    {
        $this->connect();
        $conversation = $this->conversation(['unread' => true]);
        $first = Message::factory()->create(['shop_id' => $this->shop->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'status' => 'received', 'wa_message_id' => 'wamid.1']);
        $latest = Message::factory()->create(['shop_id' => $this->shop->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'status' => 'received', 'wa_message_id' => 'wamid.2']);
        Http::fake([self::MESSAGES => Http::response(['success' => true])]);

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/conversations/{$conversation->id}/read")
            ->assertOk();

        $this->assertFalse($conversation->refresh()->unread);
        $this->assertSame('read', $first->refresh()->status);
        $this->assertSame('read', $latest->refresh()->status);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['status'] === 'read' && $r['message_id'] === 'wamid.2');
    }

    public function test_resolve_closes_the_conversation(): void
    {
        $conversation = $this->conversation(['status' => 'open', 'unread' => true]);

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/conversations/{$conversation->id}/resolve")
            ->assertOk()
            ->assertJsonPath('conversation.status', 'closed');

        $this->assertFalse($conversation->refresh()->unread);
    }

    public function test_opt_in_sets_consent_source_timestamp_and_logs_an_event(): void
    {
        $conversation = $this->conversation([], ['consent_status' => 'none']);

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/conversations/{$conversation->id}/opt-in", ['opt_in' => true, 'source' => 'manual'])
            ->assertOk()
            ->assertJsonPath('contact.consent_status', 'subscribed')
            ->assertJsonPath('contact.opt_in', true);

        $contact = $conversation->contact()->first();
        $this->assertSame('manual', $contact->opt_in_source);
        $this->assertNotNull($contact->opt_in_at);
        $this->assertDatabaseHas('activity_events', ['shop_id' => $this->shop->id, 'category' => 'system']);
    }

    public function test_opt_out_marks_unsubscribed(): void
    {
        $conversation = $this->conversation([], ['consent_status' => 'subscribed']);

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/conversations/{$conversation->id}/opt-in", ['opt_in' => false])
            ->assertOk()
            ->assertJsonPath('contact.consent_status', 'unsubscribed');
    }

    public function test_write_endpoints_are_404_for_another_shops_conversation(): void
    {
        $other = Shop::factory()->create(['country_code' => 'PK']);
        $contact = Contact::factory()->create(['shop_id' => $other->id]);
        $foreign = Conversation::factory()->create(['shop_id' => $other->id, 'contact_id' => $contact->id]);
        Http::fake();

        $this->withToken($this->sessionToken())->postJson("/api/herald/conversations/{$foreign->id}/read")->assertStatus(404);
        $this->withToken($this->sessionToken())->postJson("/api/herald/conversations/{$foreign->id}/resolve")->assertStatus(404);
        $this->withToken($this->sessionToken())->postJson("/api/herald/conversations/{$foreign->id}/opt-in", ['opt_in' => true])->assertStatus(404);
    }
}
