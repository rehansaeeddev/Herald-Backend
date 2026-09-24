<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use App\Services\WhatsApp\MediaStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneWhatsAppMediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function storedMedia(Shop $shop, string $mediaId, \DateTimeInterface $sentAt): Message
    {
        $contact = Contact::factory()->create(['shop_id' => $shop->id]);
        $conversation = Conversation::factory()->create(['shop_id' => $shop->id, 'contact_id' => $contact->id]);
        $message = Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $conversation->id,
            'direction' => 'inbound', 'type' => 'image', 'media_id' => $mediaId,
            'media_mime' => 'image/jpeg', 'media_status' => 'stored', 'sent_at' => $sentAt,
        ]);
        app(MediaStore::class)->write($shop->id, $mediaId, 'bytes', 'image/jpeg');

        return $message;
    }

    public function test_it_prunes_media_past_retention_and_keeps_recent(): void
    {
        config(['whatsapp.media_retention_days' => 90]);
        $shop = Shop::factory()->create();
        $store = app(MediaStore::class);

        $old = $this->storedMedia($shop, 'OLD', now()->subDays(120));
        $recent = $this->storedMedia($shop, 'RECENT', now()->subDays(10));

        $this->artisan('whatsapp:prune-media')->assertSuccessful();

        // Old: file deleted from disk and the row marked unavailable (not lost silently).
        Storage::disk('local')->assertMissing($store->path($shop->id, 'OLD'));
        $this->assertSame('unavailable', $old->refresh()->media_status);

        // Recent: untouched.
        Storage::disk('local')->assertExists($store->path($shop->id, 'RECENT'));
        $this->assertSame('stored', $recent->refresh()->media_status);
    }

    public function test_the_days_option_overrides_the_configured_retention(): void
    {
        config(['whatsapp.media_retention_days' => 90]);
        $shop = Shop::factory()->create();
        $store = app(MediaStore::class);

        $message = $this->storedMedia($shop, 'MEDIA_1', now()->subDays(20));

        // 20-day-old media survives the 90-day default...
        $this->artisan('whatsapp:prune-media')->assertSuccessful();
        Storage::disk('local')->assertExists($store->path($shop->id, 'MEDIA_1'));

        // ...but a tighter --days=7 sweeps it.
        $this->artisan('whatsapp:prune-media', ['--days' => 7])->assertSuccessful();
        Storage::disk('local')->assertMissing($store->path($shop->id, 'MEDIA_1'));
        $this->assertSame('unavailable', $message->refresh()->media_status);
    }
}
