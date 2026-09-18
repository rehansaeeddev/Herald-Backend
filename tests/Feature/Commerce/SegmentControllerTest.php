<?php

namespace Tests\Feature\Commerce;

use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class SegmentControllerTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function req(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->withToken($this->sessionToken())->json($method, "/api/herald/{$uri}", $body);
    }

    public function test_creates_a_segment(): void
    {
        $shop = $this->installedShop();

        $this->req('post', 'segments', [
            'name' => 'Big spenders',
            // min_spend is a major-unit amount; default currency (2 decimals) → cents.
            'criteria' => ['min_orders' => 2, 'min_spend' => '500', 'tag' => 'vip'],
        ])
            ->assertCreated()
            ->assertJsonPath('name', 'Big spenders')
            ->assertJsonPath('criteria.min_orders', 2)
            ->assertJsonPath('criteria.min_spend_cents', 50_000)
            ->assertJsonPath('criteria.tag', 'vip')
            ->assertJsonPath('is_system', false)
            ->assertJsonPath('member_count', 0);

        $this->assertDatabaseHas('segments', ['shop_id' => $shop->id, 'name' => 'Big spenders', 'is_system' => false]);
    }

    public function test_min_spend_uses_zero_decimal_currency_precision(): void
    {
        // JPY has no minor unit — "200" must become 200, not 20000 (a flat ×100).
        $this->installedShop(['currency' => 'JPY']);

        $this->req('post', 'segments', ['name' => 'Big JP', 'criteria' => ['min_spend' => '200']])
            ->assertCreated()
            ->assertJsonPath('criteria.min_spend_cents', 200);
    }

    public function test_rejects_a_non_numeric_min_spend(): void
    {
        $this->installedShop();

        $this->req('post', 'segments', ['name' => 'Junk', 'criteria' => ['min_spend' => 'lots']])
            ->assertStatus(422);
    }

    public function test_used_by_campaigns_lists_scheduled_campaigns_targeting_the_segment(): void
    {
        $shop = $this->installedShop();
        $segment = Segment::factory()->create(['shop_id' => $shop->id, 'name' => 'VIP', 'cached_count' => 0]);
        Campaign::factory()->create(['shop_id' => $shop->id, 'segment_id' => $segment->id, 'name' => 'Spring VIP', 'status' => 'scheduled']);
        // A finished campaign isn't a pending send, so it must not appear.
        Campaign::factory()->create(['shop_id' => $shop->id, 'segment_id' => $segment->id, 'name' => 'Old promo', 'status' => 'sent']);

        $this->req('get', 'segments')
            ->assertOk()
            ->assertJsonPath('data.0.used_by_campaigns', ['Spring VIP']);
    }

    public function test_create_requires_a_name(): void
    {
        $this->installedShop();

        $this->req('post', 'segments', ['criteria' => ['min_orders' => 1]])->assertStatus(422);
    }

    public function test_creates_an_all_opted_in_segment_with_no_criteria(): void
    {
        $shop = $this->installedShop();
        Contact::factory()->count(3)->create(['shop_id' => $shop->id, 'consent_status' => 'subscribed']);
        Contact::factory()->create(['shop_id' => $shop->id, 'consent_status' => 'unsubscribed']);

        $this->req('post', 'segments', ['name' => 'All opted-in'])
            ->assertCreated()
            ->assertJsonPath('criteria', [])
            ->assertJsonPath('member_count', 3);
    }

    public function test_lists_segments_with_member_counts(): void
    {
        $shop = $this->installedShop();
        Contact::factory()->count(2)->create(['shop_id' => $shop->id, 'consent_status' => 'subscribed', 'orders_count' => 10]);
        Contact::factory()->create(['shop_id' => $shop->id, 'consent_status' => 'subscribed', 'orders_count' => 0]);

        Segment::factory()->create([
            'shop_id' => $shop->id, 'name' => 'Repeat buyers', 'criteria' => ['min_orders' => 5], 'cached_count' => 0,
        ]);

        $this->req('get', 'segments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Repeat buyers')
            ->assertJsonPath('data.0.member_count', 2);
    }

    public function test_shows_a_segment_and_caches_a_fresh_count(): void
    {
        $shop = $this->installedShop();
        Contact::factory()->count(4)->create(['shop_id' => $shop->id, 'consent_status' => 'subscribed', 'total_spend_cents' => 100_000]);
        $segment = Segment::factory()->create(['shop_id' => $shop->id, 'criteria' => ['min_spend_cents' => 50_000], 'cached_count' => 0]);

        $this->req('get', "segments/{$segment->id}")
            ->assertOk()
            ->assertJsonPath('member_count', 4);

        $this->assertSame(4, $segment->fresh()->cached_count);
    }

    public function test_lists_matching_subscribed_members(): void
    {
        $shop = $this->installedShop();
        Contact::factory()->count(2)->create(['shop_id' => $shop->id, 'consent_status' => 'subscribed', 'orders_count' => 10]);
        Contact::factory()->create(['shop_id' => $shop->id, 'consent_status' => 'unsubscribed', 'orders_count' => 10]);
        $segment = Segment::factory()->create(['shop_id' => $shop->id, 'criteria' => ['min_orders' => 5]]);

        $this->req('get', "segments/{$segment->id}/members")
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_deletes_a_segment(): void
    {
        $shop = $this->installedShop();
        $segment = Segment::factory()->create(['shop_id' => $shop->id]);

        $this->req('delete', "segments/{$segment->id}")->assertNoContent();

        $this->assertDatabaseMissing('segments', ['id' => $segment->id]);
    }

    public function test_cannot_delete_a_system_segment(): void
    {
        $shop = $this->installedShop();
        $segment = Segment::factory()->create(['shop_id' => $shop->id, 'is_system' => true]);

        $this->req('delete', "segments/{$segment->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'system_segment');

        $this->assertDatabaseHas('segments', ['id' => $segment->id]);
    }

    public function test_is_shop_scoped(): void
    {
        $this->installedShop();
        $othersSegment = Segment::factory()->create(['shop_id' => Shop::factory()->create()->id]);

        $this->req('get', "segments/{$othersSegment->id}")->assertNotFound();
        $this->req('delete', "segments/{$othersSegment->id}")->assertNotFound();
    }
}
