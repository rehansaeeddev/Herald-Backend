<?php

namespace Tests\Feature\WhatsApp;

use App\Enums\TemplateStatus;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class TemplateControllerTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    public function test_index_lists_the_shops_templates(): void
    {
        $shop = $this->installedShop();
        Template::factory()->create(['shop_id' => $shop->id, 'name' => 'back_in_stock', 'category' => 'marketing']);
        Template::factory()->draft()->create(['shop_id' => $shop->id, 'name' => 'my_draft']);

        // Another shop's template must not leak in.
        $other = Shop::factory()->create();
        Template::factory()->create(['shop_id' => $other->id, 'name' => 'secret']);

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/templates')
            ->assertOk()
            ->assertJsonCount(2, 'templates')
            ->assertJsonFragment(['name' => 'back_in_stock'])
            ->assertJsonFragment(['name' => 'my_draft'])
            ->assertJsonMissing(['name' => 'secret']);
    }

    public function test_index_filters_by_status_category_and_search(): void
    {
        $shop = $this->installedShop();
        Template::factory()->create(['shop_id' => $shop->id, 'name' => 'winback_offer', 'category' => 'marketing', 'status' => TemplateStatus::Approved]);
        Template::factory()->draft()->create(['shop_id' => $shop->id, 'name' => 'promo_draft', 'category' => 'marketing']);
        Template::factory()->create(['shop_id' => $shop->id, 'name' => 'order_confirm', 'category' => 'utility', 'status' => TemplateStatus::Approved]);

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/templates?status=approved')
            ->assertOk()->assertJsonCount(2, 'templates');

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/templates?category=utility')
            ->assertOk()->assertJsonCount(1, 'templates')
            ->assertJsonPath('templates.0.name', 'order_confirm');

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/templates?q=winback')
            ->assertOk()->assertJsonCount(1, 'templates')
            ->assertJsonPath('templates.0.name', 'winback_offer');
    }

    public function test_show_returns_a_template_with_structure(): void
    {
        $shop = $this->installedShop();
        $template = Template::factory()->create([
            'shop_id' => $shop->id,
            'name' => 'shipping_update',
            'body' => 'Hi {{1}}, order {{2}} shipped',
            'components' => [
                ['type' => 'BODY', 'text' => 'Hi {{1}}, order {{2}} shipped', 'example' => ['body_text' => [['Olivia', '#1042']]]],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Track', 'url' => 'https://x.co']]],
            ],
        ]);

        $this->withToken($this->sessionToken())
            ->getJson("/api/herald/templates/{$template->id}")
            ->assertOk()
            ->assertJsonPath('template.name', 'shipping_update')
            ->assertJsonPath('template.variables', ['1', '2'])
            ->assertJsonPath('template.buttons.0.type', 'visit_website')
            ->assertJsonPath('template.can_send', true);
    }

    public function test_show_404_for_another_shops_template(): void
    {
        $this->installedShop();
        $other = Shop::factory()->create();
        $template = Template::factory()->create(['shop_id' => $other->id]);

        $this->withToken($this->sessionToken())
            ->getJson("/api/herald/templates/{$template->id}")
            ->assertNotFound();
    }

    public function test_sync_endpoint_pulls_from_meta(): void
    {
        $shop = $this->installedShop();
        WhatsappConnection::factory()->create(['shop_id' => $shop->id, 'status' => 'connected', 'waba_id' => 'WABA1']);
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['data' => [
            ['id' => 'M1', 'name' => 'promo', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'MARKETING',
                'components' => [['type' => 'BODY', 'text' => 'Hi']]],
        ]])]);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/templates/sync')
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('templates.0.name', 'promo');
    }

    public function test_sync_returns_422_when_not_connected(): void
    {
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/templates/sync')
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_connected');
    }

    public function test_sync_returns_409_on_token_error(): void
    {
        $shop = $this->installedShop();
        WhatsappConnection::factory()->create(['shop_id' => $shop->id, 'status' => 'connected', 'waba_id' => 'WABA1']);
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['error' => [
            'message' => 'expired', 'code' => 190,
        ]], 401)]);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/templates/sync')
            ->assertStatus(409)
            ->assertJsonPath('code', 'reauth_required');
    }
}
