<?php

namespace Tests\Feature\Contacts;

use App\Models\Contact;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class ContactDirectoryTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    public function test_index_lists_the_shops_contacts_only(): void
    {
        $shop = $this->installedShop();
        Contact::factory()->count(3)->create(['shop_id' => $shop->id]);
        Contact::factory()->create(['shop_id' => Shop::factory()->create()->id]);   // another shop

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/contacts')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3);
    }

    public function test_index_filters_by_consent_and_searches(): void
    {
        $shop = $this->installedShop();
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'name' => 'Ali Khan', 'wa_id' => '923001110001']);
        Contact::factory()->unsubscribed()->create(['shop_id' => $shop->id, 'name' => 'Sara Malik', 'wa_id' => '923001110002']);

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/contacts?consent=subscribed')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Ali Khan');

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/contacts?q=Sara')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Sara Malik');
    }

    public function test_index_rejects_an_unwhitelisted_sort_column(): void
    {
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/contacts?sort=consent_status')   // not whitelisted
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('sort');
    }

    public function test_index_sorts_by_spend_with_id_as_a_tiebreaker(): void
    {
        $shop = $this->installedShop();
        // Two rows tie on spend — id must break the tie deterministically.
        $first = Contact::factory()->create(['shop_id' => $shop->id, 'total_spend_cents' => 500]);
        $second = Contact::factory()->create(['shop_id' => $shop->id, 'total_spend_cents' => 500]);
        Contact::factory()->create(['shop_id' => $shop->id, 'total_spend_cents' => 9000]);

        $ids = collect($this->withToken($this->sessionToken())
            ->getJson('/api/herald/contacts?sort=total_spend_cents&dir=asc')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        // The two 500s come first, in ascending id order.
        $this->assertSame([$first->id, $second->id], array_slice($ids, 0, 2));
    }

    public function test_stats_counts_by_consent(): void
    {
        $shop = $this->installedShop();
        Contact::factory()->count(3)->subscribed()->create(['shop_id' => $shop->id]);
        Contact::factory()->count(1)->unsubscribed()->create(['shop_id' => $shop->id]);
        Contact::factory()->count(4)->create(['shop_id' => $shop->id, 'consent_status' => 'none']);

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/contacts/stats')
            ->assertOk()
            ->assertJson(['all' => 8, 'subscribed' => 3, 'unsubscribed' => 1, 'none' => 4, 'opt_in_rate' => 38]);
    }

    public function test_bulk_subscribe_requires_confirmation(): void
    {
        $shop = $this->installedShop();
        $contact = Contact::factory()->create(['shop_id' => $shop->id, 'consent_status' => 'none']);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/contacts/consent', ['ids' => [$contact->id], 'consent' => 'subscribed'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'consent_confirmation_required');

        $this->assertSame('none', $contact->fresh()->consent_status);
    }

    public function test_bulk_subscribe_with_confirmation_updates_and_logs(): void
    {
        $shop = $this->installedShop();
        $contact = Contact::factory()->create(['shop_id' => $shop->id, 'consent_status' => 'none']);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/contacts/consent', [
                'ids' => [$contact->id], 'consent' => 'subscribed', 'confirm_consent' => true,
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $contact->refresh();
        $this->assertSame('subscribed', $contact->consent_status);
        $this->assertSame('manual', $contact->opt_in_source);
        $this->assertNotNull($contact->opt_in_at);
        $this->assertDatabaseHas('activity_events', ['shop_id' => $shop->id, 'category' => 'system']);
    }

    public function test_bulk_unsubscribe_needs_no_confirmation_and_is_shop_scoped(): void
    {
        $shop = $this->installedShop();
        $mine = Contact::factory()->subscribed()->create(['shop_id' => $shop->id]);
        $theirs = Contact::factory()->subscribed()->create(['shop_id' => Shop::factory()->create()->id]);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/contacts/consent', ['ids' => [$mine->id, $theirs->id], 'consent' => 'unsubscribed'])
            ->assertOk()
            ->assertJsonPath('updated', 1);   // only my contact

        $this->assertSame('unsubscribed', $mine->fresh()->consent_status);
        $this->assertSame('subscribed', $theirs->fresh()->consent_status);   // untouched
    }
}
