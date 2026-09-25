<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/** Item 63 — the AI review surfaces: filters, per-chat pause, handoff clearing. */
class AiInboxReviewTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        $this->shop = $this->installedShop();
    }

    private function conv(array $attrs = [], array $contact = []): Conversation
    {
        $c = Contact::factory()->create(array_merge(['shop_id' => $this->shop->id], $contact));

        return Conversation::factory()->create(array_merge([
            'shop_id' => $this->shop->id, 'contact_id' => $c->id, 'last_message_at' => now(),
        ], $attrs));
    }

    private function botMessage(Conversation $c): void
    {
        $this->shop->messages()->create([
            'conversation_id' => $c->id, 'direction' => 'outbound', 'from_bot' => true,
            'type' => 'text', 'body' => 'bot answered', 'status' => 'sent', 'sent_at' => now(),
        ]);
    }

    /** @return array<int> */
    private function listIds(string $query): array
    {
        return collect($this->withToken($this->sessionToken())->getJson("/api/herald/conversations?{$query}")->assertOk()->json('data'))
            ->pluck('id')->all();
    }

    public function test_needs_you_filter_lists_only_handed_off_conversations(): void
    {
        $handed = $this->conv(['ai_handoff_at' => now()]);
        $normal = $this->conv();

        $ids = $this->listIds('ai=needs_you');

        $this->assertContains($handed->id, $ids);
        $this->assertNotContains($normal->id, $ids);
    }

    public function test_answered_filter_lists_bot_answered_but_not_handed_off(): void
    {
        $answered = $this->conv();
        $this->botMessage($answered);

        $handedButBot = $this->conv(['ai_handoff_at' => now()]);
        $this->botMessage($handedButBot);

        $plain = $this->conv();

        $ids = $this->listIds('ai=answered');

        $this->assertContains($answered->id, $ids);
        $this->assertNotContains($handedButBot->id, $ids); // it's "Needs you", not "Answered"
        $this->assertNotContains($plain->id, $ids);        // the bot never answered it
    }

    public function test_ai_pause_toggles_the_flag(): void
    {
        $c = $this->conv();

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/conversations/{$c->id}/ai-pause", ['paused' => true])
            ->assertOk()->assertJsonPath('conversation.ai_paused', true);
        $this->assertTrue($c->refresh()->ai_paused);

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/conversations/{$c->id}/ai-pause", ['paused' => false])
            ->assertOk()->assertJsonPath('conversation.ai_paused', false);
        $this->assertFalse($c->refresh()->ai_paused);
    }

    public function test_a_human_reply_clears_the_handoff_flag(): void
    {
        WhatsappConnection::factory()->create([
            'shop_id' => $this->shop->id, 'status' => 'connected', 'phone_number_id' => 'PN', 'access_token' => 'TOK',
        ]);
        Http::fake(['https://graph.facebook.com/v26.0/PN/messages' => Http::response(['messages' => [['id' => 'wamid.H']]])]);

        $c = $this->conv(['ai_handoff_at' => now(), 'window_expires_at' => now()->addHour()]);

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/conversations/{$c->id}/messages", ['type' => 'text', 'body' => 'Hi, sorry for the wait!'])
            ->assertStatus(201);

        $this->assertNull($c->refresh()->ai_handoff_at);
    }

    public function test_resolve_clears_the_handoff_flag(): void
    {
        $c = $this->conv(['ai_handoff_at' => now()]);

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/conversations/{$c->id}/resolve")
            ->assertOk();

        $this->assertNull($c->refresh()->ai_handoff_at);
    }
}
