<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class InboxReadTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    /**
     * @param  array<string, mixed>  $conversation
     * @param  array<string, mixed>  $contact
     */
    private function conversationFor(Shop $shop, array $conversation = [], array $contact = []): Conversation
    {
        $contactModel = Contact::factory()->create(array_merge(['shop_id' => $shop->id], $contact));

        return Conversation::factory()->create(array_merge(
            ['shop_id' => $shop->id, 'contact_id' => $contactModel->id],
            $conversation,
        ));
    }

    public function test_list_returns_only_this_shops_conversations_newest_first(): void
    {
        $shop = $this->installedShop();
        $this->conversationFor(Shop::factory()->create()); // another shop — excluded

        $older = $this->conversationFor($shop, ['last_message_at' => now()->subDay()]);
        $newer = $this->conversationFor($shop, ['last_message_at' => now()]);

        $response = $this->withToken($this->sessionToken())
            ->getJson('/api/herald/conversations')
            ->assertOk();

        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));
        // contact is embedded (eager-loaded, no lazy-load violation)
        $this->assertNotNull($response->json('data.0.contact.wa_id'));
    }

    public function test_list_filters_by_unread_status_and_search(): void
    {
        $shop = $this->installedShop();
        $unread = $this->conversationFor($shop, ['unread' => true, 'status' => 'open']);
        $this->conversationFor($shop, ['unread' => false, 'status' => 'open']);
        $closed = $this->conversationFor($shop, ['status' => 'closed', 'unread' => false]);
        $named = $this->conversationFor($shop, [], ['name' => 'Zzqxwv Uniquecontact']);

        $this->withToken($this->sessionToken())->getJson('/api/herald/conversations?unread=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $unread->id);

        $this->withToken($this->sessionToken())->getJson('/api/herald/conversations?status=closed')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $closed->id);

        $this->withToken($this->sessionToken())->getJson('/api/herald/conversations?search=Zzqxwv')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $named->id);
    }

    public function test_thread_returns_conversation_and_its_messages(): void
    {
        $shop = $this->installedShop();
        $conversation = $this->conversationFor($shop);
        Message::factory()->count(3)->create(['shop_id' => $shop->id, 'conversation_id' => $conversation->id]);

        $this->withToken($this->sessionToken())
            ->getJson("/api/herald/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('conversation.id', $conversation->id)
            ->assertJsonCount(3, 'data');
    }

    public function test_another_shops_conversation_returns_404(): void
    {
        $this->installedShop();
        $foreign = $this->conversationFor(Shop::factory()->create());

        $this->withToken($this->sessionToken())
            ->getJson("/api/herald/conversations/{$foreign->id}")
            ->assertStatus(404);
    }
}
