<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\ArchiveWhatsAppMedia;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\MediaProxy;
use App\Services\WhatsApp\MediaStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ArchiveWhatsAppMediaTest extends TestCase
{
    use RefreshDatabase;

    private string $bytes = 'the-image-bytes';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function shopWithConnection(string $status = 'connected'): Shop
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => $status, 'phone_number_id' => 'PN', 'access_token' => 'TOKEN',
        ]);

        return $shop;
    }

    private function mediaMessage(Shop $shop, string $mediaId, string $status = 'pending'): Message
    {
        $contact = Contact::factory()->create(['shop_id' => $shop->id]);
        $conversation = Conversation::factory()->create(['shop_id' => $shop->id, 'contact_id' => $contact->id]);

        return Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $conversation->id,
            'direction' => 'inbound', 'type' => 'image', 'media_id' => $mediaId,
            'media_mime' => 'image/jpeg', 'media_status' => $status,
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

    public function test_it_downloads_and_caches_the_media_and_marks_it_stored(): void
    {
        $shop = $this->shopWithConnection();
        $message = $this->mediaMessage($shop, 'MEDIA_1');
        $this->fakeDownload('MEDIA_1');

        (new ArchiveWhatsAppMedia($message->id))->handle(app(MediaProxy::class));

        $store = app(MediaStore::class);
        Storage::disk('local')->assertExists($store->path($shop->id, 'MEDIA_1'));
        $this->assertSame('stored', $message->refresh()->media_status);
    }

    public function test_a_failed_download_throws_so_the_queue_retries(): void
    {
        $shop = $this->shopWithConnection();
        $message = $this->mediaMessage($shop, 'MEDIA_1');
        Http::fake(['https://graph.facebook.com/v26.0/MEDIA_1*' => Http::response([], 500)]);

        $this->expectException(WhatsAppApiException::class);
        (new ArchiveWhatsAppMedia($message->id))->handle(app(MediaProxy::class));
    }

    public function test_the_failed_hook_marks_the_message_unavailable(): void
    {
        $shop = $this->shopWithConnection();
        $message = $this->mediaMessage($shop, 'MEDIA_1');

        (new ArchiveWhatsAppMedia($message->id))->failed(new \RuntimeException('gave up'));

        $this->assertSame('unavailable', $message->refresh()->media_status);
    }

    public function test_no_live_connection_throws_to_retry(): void
    {
        $shop = $this->shopWithConnection('disconnected');
        $message = $this->mediaMessage($shop, 'MEDIA_1');
        Http::preventStrayRequests();

        $this->expectException(\RuntimeException::class);
        (new ArchiveWhatsAppMedia($message->id))->handle(app(MediaProxy::class));
    }

    public function test_already_stored_is_a_noop(): void
    {
        $shop = $this->shopWithConnection();
        $message = $this->mediaMessage($shop, 'MEDIA_1', status: 'stored');
        Http::preventStrayRequests();

        (new ArchiveWhatsAppMedia($message->id))->handle(app(MediaProxy::class));

        Http::assertNothingSent();
        $this->assertSame('stored', $message->refresh()->media_status);
    }
}
