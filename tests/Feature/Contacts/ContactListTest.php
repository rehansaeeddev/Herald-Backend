<?php

namespace Tests\Feature\Contacts;

use App\Models\Contact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class ContactListTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function req(string $uri): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson("/api/herald/{$uri}");
    }

    public function test_country_is_derived_from_the_phone_number(): void
    {
        $shop = $this->installedShop();
        Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']); // PK
        Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '14155552671']);   // US

        $this->req('contacts')
            ->assertOk()
            ->assertJsonFragment(['country' => 'PK'])
            ->assertJsonFragment(['country' => 'US']);
    }

    public function test_search_under_three_characters_is_ignored(): void
    {
        $shop = $this->installedShop();
        Contact::factory()->create(['shop_id' => $shop->id, 'name' => 'Findme Please', 'wa_id' => '923001110001']);
        Contact::factory()->count(2)->create(['shop_id' => $shop->id, 'name' => 'Someone Else']);

        // 2 chars → not filtered (no full-table LIKE): all three come back.
        $this->req('contacts?q=fi')->assertOk()->assertJsonCount(3, 'data');

        // 3 chars → filtered to the match.
        $this->req('contacts?q=fin')->assertOk()->assertJsonCount(1, 'data');
    }
}
