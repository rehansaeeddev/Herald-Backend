<?php

namespace Tests\Feature\Ai;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class SuggestReplyTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    private const CHAT = 'https://api.groq.com/openai/v1/chat/completions';

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        $this->shop = $this->installedShop();
        config(['ai.api_key' => 'test-key']);
    }

    private function conversation(?Shop $shop = null): Conversation
    {
        $shop ??= $this->shop;
        $contact = Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'name' => 'Ali']);

        return Conversation::factory()->create([
            'shop_id' => $shop->id, 'contact_id' => $contact->id,
            'window_expires_at' => now()->addHour(), 'last_message_at' => now(),
        ]);
    }

    private function fakeChat(string $content): void
    {
        Http::fake([self::CHAT => Http::response([
            'model' => 'llama-3.3-70b-versatile',
            'choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']],
        ])]);
    }

    private function suggestUrl(Conversation $conversation): string
    {
        return "/api/ai/conversations/{$conversation->id}/suggest-reply";
    }

    public function test_it_requires_a_session_token(): void
    {
        $this->postJson($this->suggestUrl($this->conversation()))->assertUnauthorized();
    }

    public function test_it_returns_a_suggestion(): void
    {
        $this->fakeChat(json_encode(['reply' => 'It ships tomorrow.', 'confidence' => 0.9, 'handoff' => false, 'reason' => '']));

        $this->withToken($this->sessionToken())
            ->postJson($this->suggestUrl($this->conversation()))
            ->assertOk()
            // reason is a code, empty on a normal reply → null in the payload.
            ->assertJson(['reply' => 'It ships tomorrow.', 'confidence' => 0.9, 'handoff' => false, 'reason' => null]);
    }

    public function test_another_shops_conversation_is_404(): void
    {
        $foreign = $this->conversation(Shop::factory()->create());
        Http::preventStrayRequests();

        $this->withToken($this->sessionToken())
            ->postJson($this->suggestUrl($foreign))
            ->assertNotFound();
    }

    public function test_it_returns_a_handoff_when_ai_is_off(): void
    {
        config(['ai.api_key' => null]);
        Http::preventStrayRequests();

        $this->withToken($this->sessionToken())
            ->postJson($this->suggestUrl($this->conversation()))
            ->assertOk()
            ->assertJson(['handoff' => true, 'reply' => '']);
    }
}
