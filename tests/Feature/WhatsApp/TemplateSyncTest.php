<?php

namespace Tests\Feature\WhatsApp;

use App\Enums\TemplateStatus;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use App\Services\WhatsApp\TemplateManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TemplateSyncTest extends TestCase
{
    use RefreshDatabase;

    private const TEMPLATES_URL = 'https://graph.facebook.com/v26.0/*/message_templates*';

    private function connectedShop(string $waba = 'WABA1'): Shop
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id,
            'status' => 'connected',
            'waba_id' => $waba,
            'access_token' => 'TOKEN',
        ]);

        return $shop;
    }

    /** One Meta template payload. */
    private function metaTemplate(string $name, string $status = 'APPROVED', string $category = 'MARKETING'): array
    {
        return [
            'id' => 'META_'.$name,
            'name' => $name,
            'language' => 'en_US',
            'status' => $status,
            'category' => $category,
            'components' => [
                ['type' => 'BODY', 'text' => "Hi {{1}}, about {$name}", 'example' => ['body_text' => [['Olivia']]]],
            ],
        ];
    }

    public function test_sync_maps_and_stores_meta_templates(): void
    {
        $shop = $this->connectedShop();
        Http::fake([self::TEMPLATES_URL => Http::response(['data' => [
            $this->metaTemplate('back_in_stock', 'APPROVED', 'MARKETING'),
            $this->metaTemplate('cod_confirm', 'PENDING', 'UTILITY'),
            $this->metaTemplate('old_promo', 'PENDING_DELETION', 'MARKETING'),
        ]])]);

        $count = app(TemplateManager::class)->sync($shop);

        $this->assertSame(3, $count);
        $approved = $shop->templates()->where('name', 'back_in_stock')->first();
        $this->assertSame(TemplateStatus::Approved, $approved->status);
        $this->assertSame('marketing', $approved->category);
        $this->assertSame('META_back_in_stock', $approved->meta_template_id);
        $this->assertSame('Hi {{1}}, about back_in_stock', $approved->body);
        $this->assertSame('BODY', $approved->components[0]['type']);

        $this->assertSame(TemplateStatus::InReview, $shop->templates()->where('name', 'cod_confirm')->first()->status);
        // PENDING_DELETION is terminal → disabled, never in_review.
        $this->assertSame(TemplateStatus::Disabled, $shop->templates()->where('name', 'old_promo')->first()->status);
    }

    public function test_sync_follows_paging_next(): void
    {
        $shop = $this->connectedShop();
        Http::fake([self::TEMPLATES_URL => Http::sequence()
            ->push([
                'data' => [$this->metaTemplate('page1_a')],
                'paging' => ['next' => 'https://graph.facebook.com/v26.0/WABA1/message_templates?after=CURSOR'],
            ])
            ->push(['data' => [$this->metaTemplate('page2_b')]]),
        ]);

        $count = app(TemplateManager::class)->sync($shop);

        $this->assertSame(2, $count);
        $this->assertDatabaseHas('templates', ['shop_id' => $shop->id, 'name' => 'page1_a']);
        $this->assertDatabaseHas('templates', ['shop_id' => $shop->id, 'name' => 'page2_b']);
    }

    public function test_sync_writes_into_every_shop_sharing_the_waba(): void
    {
        $shopA = $this->connectedShop('SHARED_WABA');
        $shopB = $this->connectedShop('SHARED_WABA');
        Http::fake([self::TEMPLATES_URL => Http::response(['data' => [$this->metaTemplate('shared_promo')]])]);

        app(TemplateManager::class)->sync($shopA);

        $this->assertDatabaseHas('templates', ['shop_id' => $shopA->id, 'name' => 'shared_promo']);
        $this->assertDatabaseHas('templates', ['shop_id' => $shopB->id, 'name' => 'shared_promo']);
    }

    public function test_sync_prunes_deleted_templates_but_keeps_drafts(): void
    {
        $shop = $this->connectedShop();
        // A previously-synced template Meta no longer returns.
        Template::factory()->create(['shop_id' => $shop->id, 'name' => 'gone', 'language' => 'en_US']);
        // A local draft that must survive the sync.
        Template::factory()->draft()->create(['shop_id' => $shop->id, 'name' => 'my_draft', 'language' => 'en_US']);

        Http::fake([self::TEMPLATES_URL => Http::response(['data' => [$this->metaTemplate('still_here')]])]);

        app(TemplateManager::class)->sync($shop);

        $this->assertDatabaseMissing('templates', ['shop_id' => $shop->id, 'name' => 'gone']);
        $this->assertDatabaseHas('templates', ['shop_id' => $shop->id, 'name' => 'my_draft']);
        $this->assertDatabaseHas('templates', ['shop_id' => $shop->id, 'name' => 'still_here']);
    }

    public function test_sync_preserves_local_only_counters(): void
    {
        $shop = $this->connectedShop();
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 'winback', 'language' => 'en_US',
            'status' => TemplateStatus::Rejected, 'sends_count' => 42, 'last_used_at' => now()->subDay(),
        ]);

        Http::fake([self::TEMPLATES_URL => Http::response(['data' => [
            $this->metaTemplate('winback', 'APPROVED', 'MARKETING'),
        ]])]);

        app(TemplateManager::class)->sync($shop);

        $row = $shop->templates()->where('name', 'winback')->first();
        $this->assertSame(TemplateStatus::Approved, $row->status);   // status updated from Meta
        $this->assertSame(42, $row->sends_count);                    // counter preserved
        $this->assertNotNull($row->last_used_at);
    }

    public function test_sync_throws_when_not_connected(): void
    {
        $shop = Shop::factory()->create();

        $this->expectException(WhatsAppNotConnected::class);
        app(TemplateManager::class)->sync($shop);
    }

    public function test_sync_maps_token_error_to_reauth(): void
    {
        $shop = $this->connectedShop();
        Http::fake([self::TEMPLATES_URL => Http::response(['error' => [
            'message' => 'Session has expired', 'code' => 190,
        ]], 401)]);

        $this->expectException(WhatsAppReauthRequired::class);
        app(TemplateManager::class)->sync($shop);
    }
}
