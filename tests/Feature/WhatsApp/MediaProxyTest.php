<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class MediaProxyTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    private Shop $shop;

    private string $bytes = 'the-image-bytes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        $this->shop = $this->installedShop();
        Storage::fake('local');
    }

    private function connect(): void
    {
        WhatsappConnection::factory()->create([
            'shop_id' => $this->shop->id, 'status' => 'connected', 'phone_number_id' => 'PN', 'access_token' => 'TOKEN',
        ]);
    }

    private function messageWithMedia(Shop $shop, string $mediaId): void
    {
        $contact = Contact::factory()->create(['shop_id' => $shop->id]);
        $conversation = Conversation::factory()->create(['shop_id' => $shop->id, 'contact_id' => $contact->id]);
        Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $conversation->id,
            'direction' => 'inbound', 'type' => 'image', 'media_id' => $mediaId, 'media_mime' => 'image/jpeg',
        ]);
    }

    private function fakeDownload(string $mediaId): void
    {
        Http::fake([
            "https://graph.facebook.com/v26.0/{$mediaId}*" => Http::response([
                'url' => 'https://lookaside.fbsbx.com/m/'.$mediaId,
                'mime_type' => 'image/jpeg',
                'sha256' => hash('sha256', $this->bytes),
                'file_size' => strlen($this->bytes),
            ]),
            'https://lookaside.fbsbx.com/*' => Http::response($this->bytes, 200),
        ]);
    }

    public function test_it_streams_media_for_a_shop_message(): void
    {
        $this->connect();
        $this->messageWithMedia($this->shop, 'MEDIA_1');
        $this->fakeDownload('MEDIA_1');

        $response = $this->withToken($this->sessionToken())->get('/api/herald/media/MEDIA_1');

        $response->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame($this->bytes, $response->streamedContent());
    }

    public function test_it_caches_and_does_not_redownload(): void
    {
        $this->connect();
        $this->messageWithMedia($this->shop, 'MEDIA_1');
        $this->fakeDownload('MEDIA_1');

        $this->withToken($this->sessionToken())->get('/api/herald/media/MEDIA_1')->assertOk();
        $this->withToken($this->sessionToken())->get('/api/herald/media/MEDIA_1')->assertOk();

        // Meta was hit once (metadata + binary = 2), not twice.
        Http::assertSentCount(2);
    }

    public function test_unknown_media_id_is_404(): void
    {
        $this->connect();
        Http::fake();

        $this->withToken($this->sessionToken())->get('/api/herald/media/UNKNOWN')->assertStatus(404);
        Http::assertNothingSent();
    }

    public function test_another_shops_media_is_404(): void
    {
        $this->connect();
        $this->messageWithMedia(Shop::factory()->create(), 'FOREIGN');
        Http::fake();

        $this->withToken($this->sessionToken())->get('/api/herald/media/FOREIGN')->assertStatus(404);
        Http::assertNothingSent();
    }

    public function test_not_connected_is_409(): void
    {
        $this->messageWithMedia($this->shop, 'MEDIA_1');
        Http::fake();

        $this->withToken($this->sessionToken())->get('/api/herald/media/MEDIA_1')->assertStatus(409);
    }
}
