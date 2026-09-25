<?php

namespace Tests\Feature\Ai;

use App\Jobs\AutoReplyToConversation;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\Ai\AutoReplyPolicy;
use App\Services\Ai\ReplySuggester;
use App\Services\WhatsApp\Inbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AutoReplyToConversationTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = 'https://api.groq.com/openai/v1/chat/completions';

    private const WA = 'https://graph.facebook.com/v26.0/PN/messages';

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.api_key' => 'test-key']);
    }

    /** @return array{0: Shop, 1: WhatsappConnection, 2: Conversation, 3: Message} */
    private function scenario(array $connection = []): array
    {
        $shop = Shop::factory()->create();
        $conn = WhatsappConnection::factory()->create(array_merge([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN', 'access_token' => 'TOK',
            'ai_mode' => 'auto', 'ai_away' => true, 'ai_confidence' => 'balanced',
            'ai_daily_cap' => 200, 'ai_per_conversation_cap' => 3,
            'ai_knowledge' => 'We deliver in 3-5 working days. Returns within 7 days.',
        ], $connection));
        $contact = Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        $conversation = Conversation::factory()->create([
            'shop_id' => $shop->id, 'contact_id' => $contact->id,
            'window_expires_at' => now()->addHour(), 'last_message_at' => now(), 'unread' => true,
        ]);
        $inbound = $shop->messages()->create([
            'conversation_id' => $conversation->id, 'direction' => 'inbound', 'type' => 'text',
            'body' => 'Where is my order?', 'status' => 'received', 'sent_at' => now(),
        ]);

        return [$shop, $conn, $conversation, $inbound];
    }

    private function fakeChat(array $content): void
    {
        Http::fake([
            self::CHAT => Http::response(['choices' => [['message' => ['content' => json_encode($content)]]]]),
            self::WA => Http::response(['messages' => [['id' => 'wamid.OUT']]]),
        ]);
    }

    private function fire(Conversation $conversation, Message $inbound): void
    {
        (new AutoReplyToConversation($conversation->id, $inbound->id))
            ->handle(app(AutoReplyPolicy::class), app(ReplySuggester::class), app(Inbox::class));
    }

    public function test_a_confident_reply_is_sent_from_bot_with_the_disclosure(): void
    {
        [$shop, , $conversation, $inbound] = $this->scenario();
        $this->fakeChat(['reply' => 'It ships within 3-5 working days.', 'confidence' => 0.9, 'handoff' => false]);

        $this->fire($conversation, $inbound);

        $bot = $shop->messages()->where('from_bot', true)->first();
        $this->assertNotNull($bot);
        $this->assertStringContainsString('It ships within 3-5 working days.', (string) $bot->body);
        $this->assertStringContainsString('automated assistant', (string) $bot->body); // first-message disclosure
        $this->assertTrue($conversation->refresh()->unread);           // kept unread for review
        $this->assertNotNull($conversation->last_bot_reply_at);
        $this->assertSame('ai_auto_reply', $shop->activityEvents()->latest('id')->first()->meta['type']);
    }

    public function test_low_confidence_hands_off_without_sending(): void
    {
        [$shop, , $conversation, $inbound] = $this->scenario();
        $this->fakeChat(['reply' => 'maybe next week', 'confidence' => 0.2, 'handoff' => false]);

        $this->fire($conversation, $inbound);

        $this->assertNotNull($conversation->refresh()->ai_handoff_at);
        $this->assertFalse($shop->messages()->where('from_bot', true)->exists());
        $this->assertSame('ai_handoff', $shop->activityEvents()->latest('id')->first()->meta['type']);
    }

    public function test_handoff_sends_one_holding_message_when_enabled(): void
    {
        [$shop, , $conversation, $inbound] = $this->scenario(['ai_holding_enabled' => true, 'ai_holding_message' => 'We are closed, back at 10am.']);
        $this->fakeChat(['reply' => '', 'confidence' => 0.1, 'handoff' => true, 'reason' => 'missing_fact']);

        $this->fire($conversation, $inbound);

        $holding = $shop->messages()->where('direction', 'outbound')->where('from_bot', false)->first();
        $this->assertNotNull($holding);
        $this->assertStringContainsString('back at 10am', (string) $holding->body);
        $this->assertNotNull($conversation->refresh()->ai_handoff_at);
    }

    public function test_debounce_skips_when_a_newer_inbound_arrived(): void
    {
        [$shop, , $conversation, $inbound] = $this->scenario();
        $shop->messages()->create([
            'conversation_id' => $conversation->id, 'direction' => 'inbound', 'type' => 'text',
            'body' => 'actually never mind', 'status' => 'received', 'sent_at' => now(),
        ]);
        Http::preventStrayRequests();

        $this->fire($conversation, $inbound);

        $this->assertFalse($shop->messages()->where('from_bot', true)->exists());
        $this->assertNull($conversation->refresh()->ai_handoff_at);
    }

    public function test_skips_when_a_human_replied_recently(): void
    {
        [$shop, , $conversation, $inbound] = $this->scenario();
        $shop->messages()->create([
            'conversation_id' => $conversation->id, 'direction' => 'outbound', 'from_bot' => false,
            'type' => 'text', 'body' => 'On it!', 'status' => 'sent', 'sent_at' => now(),
        ]);
        Http::preventStrayRequests();

        $this->fire($conversation, $inbound);

        $this->assertFalse($shop->messages()->where('from_bot', true)->exists());
    }

    public function test_over_the_per_conversation_cap_hands_off(): void
    {
        [$shop, , $conversation, $inbound] = $this->scenario(['ai_per_conversation_cap' => 1]);
        $shop->messages()->create([
            'conversation_id' => $conversation->id, 'direction' => 'outbound', 'from_bot' => true,
            'type' => 'text', 'body' => 'earlier bot reply', 'status' => 'sent', 'sent_at' => now()->subMinutes(30),
        ]);
        Http::preventStrayRequests(); // capped → handoff before any AI/WA call

        $this->fire($conversation, $inbound);

        $this->assertNotNull($conversation->refresh()->ai_handoff_at);
        $this->assertSame(1, $shop->messages()->where('from_bot', true)->count()); // no new bot reply
    }

    public function test_it_is_idempotent_across_retries(): void
    {
        [$shop, , $conversation, $inbound] = $this->scenario();
        $this->fakeChat(['reply' => 'It ships soon.', 'confidence' => 0.9, 'handoff' => false]);

        $this->fire($conversation, $inbound);
        $this->fire($conversation, $inbound); // retry / duplicate dispatch

        $this->assertSame(1, $shop->messages()->where('from_bot', true)->count());
        $this->assertSame(1, $shop->activityEvents()->where('category', 'reply')->count());
    }

    public function test_does_nothing_when_not_eligible(): void
    {
        [$shop, , $conversation, $inbound] = $this->scenario(['ai_mode' => 'suggest']); // suggestions only
        Http::preventStrayRequests();

        $this->fire($conversation, $inbound);

        $this->assertFalse($shop->messages()->where('from_bot', true)->exists());
        $this->assertNull($conversation->refresh()->ai_handoff_at);
    }
}
