<?php

namespace Tests\Feature\WhatsApp;

use App\Enums\TemplateStatus;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TemplateStatusWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function statusChange(string $waba, string $event, array $overrides = []): array
    {
        return ['entry' => [[
            'id' => $waba,
            'changes' => [[
                'field' => 'message_template_status_update',
                'value' => array_merge([
                    'event' => $event,
                    'message_template_id' => 'M1',
                    'message_template_name' => 'promo',
                    'message_template_language' => 'en_US',
                ], $overrides),
            ]],
        ]]];
    }

    public function test_rejection_updates_every_shop_sharing_the_waba(): void
    {
        $shopA = Shop::factory()->create();
        $shopB = Shop::factory()->create();
        foreach ([$shopA, $shopB] as $shop) {
            WhatsappConnection::factory()->create(['shop_id' => $shop->id, 'status' => 'connected', 'waba_id' => 'WABA1']);
            Template::factory()->create([
                'shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US',
                'status' => TemplateStatus::InReview, 'meta_template_id' => 'M1',
            ]);
        }

        (new ProcessWhatsAppWebhook($this->statusChange('WABA1', 'REJECTED', [
            'reason' => 'Variables at the start are not allowed.',
        ])))->handle();

        foreach ([$shopA, $shopB] as $shop) {
            $row = $shop->templates()->where('name', 'promo')->first();
            $this->assertSame(TemplateStatus::Rejected, $row->status);
            $this->assertSame('Variables at the start are not allowed.', $row->rejection_reason);
        }
    }

    public function test_approval_clears_the_rejection_reason(): void
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create(['shop_id' => $shop->id, 'status' => 'connected', 'waba_id' => 'WABA1']);
        Template::factory()->rejected()->create([
            'shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1',
        ]);

        (new ProcessWhatsAppWebhook($this->statusChange('WABA1', 'APPROVED')))->handle();

        $row = $shop->templates()->where('name', 'promo')->first();
        $this->assertSame(TemplateStatus::Approved, $row->status);
        $this->assertNull($row->rejection_reason);
    }

    public function test_matches_by_name_and_language_and_backfills_meta_id(): void
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create(['shop_id' => $shop->id, 'status' => 'connected', 'waba_id' => 'WABA1']);
        // A draft that was just submitted — no meta id locally yet.
        Template::factory()->draft()->create([
            'shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US',
        ]);

        (new ProcessWhatsAppWebhook($this->statusChange('WABA1', 'APPROVED')))->handle();

        $row = $shop->templates()->where('name', 'promo')->first();
        $this->assertSame(TemplateStatus::Approved, $row->status);
        $this->assertSame('M1', $row->meta_template_id);
    }

    public function test_unknown_template_is_a_no_op(): void
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create(['shop_id' => $shop->id, 'status' => 'connected', 'waba_id' => 'WABA1']);

        (new ProcessWhatsAppWebhook($this->statusChange('WABA1', 'REJECTED')))->handle();

        $this->assertDatabaseCount('templates', 0);
    }

    public function test_ignores_a_waba_no_connected_shop_owns(): void
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create(['shop_id' => $shop->id, 'status' => 'connected', 'waba_id' => 'WABA1']);
        Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);

        (new ProcessWhatsAppWebhook($this->statusChange('OTHER_WABA', 'REJECTED')))->handle();

        // Untouched — the event was for a different account.
        $this->assertSame(TemplateStatus::Approved, $shop->templates()->where('name', 'promo')->first()->status);
    }
}
