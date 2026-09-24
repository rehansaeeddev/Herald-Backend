<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class InboxReplyTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    private const MESSAGES = 'https://graph.facebook.com/v26.0/PN/messages';

    private const MEDIA = 'https://graph.facebook.com/v26.0/PN/media';

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        $this->shop = $this->installedShop();
    }

    private function connect(array $overrides = []): WhatsappConnection
    {
        return WhatsappConnection::factory()->create(array_merge([
            'shop_id' => $this->shop->id, 'status' => 'connected',
            'phone_number_id' => 'PN', 'access_token' => 'TOKEN',
            'require_opt_in' => true, 'allow_marketing' => true, 'allow_utility' => true,
        ], $overrides));
    }

    private function conversation(array $overrides = [], array $contact = []): Conversation
    {
        $contactModel = Contact::factory()->create(array_merge(['shop_id' => $this->shop->id], $contact));

        return Conversation::factory()->create(array_merge([
            'shop_id' => $this->shop->id, 'contact_id' => $contactModel->id,
            'window_expires_at' => now()->addHour(), 'last_message_at' => now(),
        ], $overrides));
    }

    private function reply(Conversation $conversation, array $body): TestResponse
    {
        return $this->withToken($this->sessionToken())
            ->postJson("/api/herald/conversations/{$conversation->id}/messages", $body);
    }

    public function test_text_reply_inside_the_window_is_sent(): void
    {
        $this->connect();
        Http::fake([self::MESSAGES => Http::response(['messages' => [['id' => 'wamid.OUT']]])]);

        $this->reply($this->conversation(), ['type' => 'text', 'body' => 'Hello'])
            ->assertStatus(201)
            ->assertJsonPath('message.status', 'sent')
            ->assertJsonPath('message.wa_message_id', 'wamid.OUT');
    }

    public function test_text_reply_outside_the_window_is_422_and_sends_nothing(): void
    {
        $this->connect();
        Http::fake();

        $this->reply($this->conversation(['window_expires_at' => now()->subHour()]), ['type' => 'text', 'body' => 'Hello'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'window_closed');

        $this->assertDatabaseCount('messages', 0);
        Http::assertNothingSent();
    }

    public function test_meta_131047_marks_message_failed_and_returns_window_closed(): void
    {
        $this->connect();
        $conversation = $this->conversation();
        Http::fake([self::MESSAGES => Http::response(['error' => ['message' => 'window', 'code' => 131047]], 400)]);

        $this->reply($conversation, ['type' => 'text', 'body' => 'Hi'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'window_closed');

        $this->assertDatabaseHas('messages', ['conversation_id' => $conversation->id, 'status' => 'failed']);
    }

    public function test_idempotent_client_message_id_returns_the_original(): void
    {
        $this->connect();
        $conversation = $this->conversation();
        Http::fake([self::MESSAGES => Http::response(['messages' => [['id' => 'wamid.ONCE']]])]);

        $first = $this->reply($conversation, ['type' => 'text', 'body' => 'Hi', 'client_message_id' => 'abc-123'])->assertStatus(201);
        $second = $this->reply($conversation, ['type' => 'text', 'body' => 'Hi', 'client_message_id' => 'abc-123'])->assertStatus(201);

        $this->assertSame($first->json('message.id'), $second->json('message.id'));
        $this->assertSame(1, Message::where('shop_id', $this->shop->id)->count());
        Http::assertSentCount(1);
    }

    public function test_template_not_approved_is_422(): void
    {
        $this->connect();
        Http::fake();

        $this->reply($this->conversation([], ['consent_status' => 'subscribed']), [
            'type' => 'template', 'template' => 'ghost', 'language' => 'en_US',
        ])->assertStatus(422)->assertJsonPath('code', 'template_not_approved');

        Http::assertNothingSent();
    }

    public function test_marketing_template_requires_subscribed_contact(): void
    {
        $this->connect();
        Template::factory()->create(['shop_id' => $this->shop->id, 'name' => 'promo', 'language' => 'en_US', 'category' => 'marketing', 'status' => 'approved']);

        $this->reply($this->conversation([], ['consent_status' => 'none']), [
            'type' => 'template', 'template' => 'promo', 'language' => 'en_US',
        ])->assertStatus(403)->assertJsonPath('code', 'not_opted_in');
    }

    public function test_disabled_category_is_403(): void
    {
        $this->connect(['allow_marketing' => false]);
        Template::factory()->create(['shop_id' => $this->shop->id, 'name' => 'promo', 'language' => 'en_US', 'category' => 'marketing', 'status' => 'approved']);

        $this->reply($this->conversation([], ['consent_status' => 'subscribed']), [
            'type' => 'template', 'template' => 'promo', 'language' => 'en_US',
        ])->assertStatus(403)->assertJsonPath('code', 'category_disabled');
    }

    public function test_approved_template_with_consent_is_sent(): void
    {
        $this->connect();
        Template::factory()->create(['shop_id' => $this->shop->id, 'name' => 'promo', 'language' => 'en_US', 'category' => 'marketing', 'status' => 'approved']);
        Http::fake([self::MESSAGES => Http::response(['messages' => [['id' => 'wamid.TPL']]])]);

        $this->reply($this->conversation([], ['consent_status' => 'subscribed']), [
            'type' => 'template', 'template' => 'promo', 'language' => 'en_US',
        ])->assertStatus(201)->assertJsonPath('message.status', 'sent');
    }

    public function test_meta_132001_returns_template_rejected_not_a_generic_failure(): void
    {
        // Approved in our DB (so the gate passes) but Meta rejects it as not
        // approved/existing — the merchant should see an honest template error.
        $this->connect();
        Template::factory()->create(['shop_id' => $this->shop->id, 'name' => 'promo', 'language' => 'en_US', 'category' => 'marketing', 'status' => 'approved']);
        Http::fake([self::MESSAGES => Http::response(['error' => ['message' => 'template does not exist', 'code' => 132001]], 400)]);

        $this->reply($this->conversation([], ['consent_status' => 'subscribed']), [
            'type' => 'template', 'template' => 'promo', 'language' => 'en_US',
        ])->assertStatus(422)->assertJsonPath('code', 'template_rejected');
    }

    public function test_reauth_required_returns_409_and_flags_the_connection(): void
    {
        $connection = $this->connect();
        $conversation = $this->conversation();
        Http::fake([self::MESSAGES => Http::response(['error' => ['message' => 'bad token', 'code' => 190]], 401)]);

        $this->reply($conversation, ['type' => 'text', 'body' => 'Hi'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'reauth_required');

        $this->assertSame('reauth_required', $connection->fresh()->status);
        $this->assertDatabaseHas('messages', ['conversation_id' => $conversation->id, 'status' => 'failed']);
    }

    public function test_reply_without_a_connection_is_422_not_connected(): void
    {
        Http::fake();

        $this->reply($this->conversation(), ['type' => 'text', 'body' => 'Hi'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_connected');
    }

    public function test_media_reply_uploads_then_sends(): void
    {
        $this->connect();
        $conversation = $this->conversation();
        Http::fake([
            self::MEDIA => Http::response(['id' => 'MEDIA_1']),
            self::MESSAGES => Http::response(['messages' => [['id' => 'wamid.IMG']]]),
        ]);

        $this->withToken($this->sessionToken())
            ->post("/api/herald/conversations/{$conversation->id}/messages", [
                'type' => 'media', 'file' => UploadedFile::fake()->image('photo.jpg'), 'caption' => 'a pic',
            ])
            ->assertStatus(201)
            ->assertJsonPath('message.status', 'sent')
            ->assertJsonPath('message.media_id', 'MEDIA_1');
    }

    public function test_media_reply_rejects_an_unsupported_type(): void
    {
        $this->connect();
        $conversation = $this->conversation();
        Http::fake();

        $this->withToken($this->sessionToken())
            ->post("/api/herald/conversations/{$conversation->id}/messages", [
                'type' => 'media', 'file' => UploadedFile::fake()->create('evil.exe', 10, 'application/x-msdownload'),
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_media');

        Http::assertNothingSent();
    }
}
