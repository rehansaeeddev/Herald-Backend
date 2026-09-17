<?php

namespace Tests\Feature\Commerce;

use App\Models\Contact;
use App\Models\Segment;
use App\Models\Shop;
use App\Services\Commerce\SegmentMembers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SegmentMembersTest extends TestCase
{
    use RefreshDatabase;

    private SegmentMembers $members;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->members = app(SegmentMembers::class);
        $this->shop = Shop::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function contact(array $attributes): Contact
    {
        return Contact::factory()->create(array_merge(['shop_id' => $this->shop->id], $attributes));
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    private function segment(array $criteria): Segment
    {
        return Segment::factory()->create(['shop_id' => $this->shop->id, 'criteria' => $criteria]);
    }

    public function test_null_segment_returns_all_subscribed_contacts(): void
    {
        $this->contact(['consent_status' => 'subscribed']);
        $this->contact(['consent_status' => 'subscribed']);
        $this->contact(['consent_status' => 'unsubscribed']);
        $this->contact(['consent_status' => 'none']);

        $this->assertSame(2, $this->members->query($this->shop, null)->count());
    }

    public function test_only_subscribed_contacts_ever_match(): void
    {
        // All three qualify on the criteria; only the subscribed one may match.
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 10]);
        $this->contact(['consent_status' => 'unsubscribed', 'orders_count' => 10]);
        $this->contact(['consent_status' => 'none', 'orders_count' => 10]);

        $matched = $this->members->query($this->shop, $this->segment(['min_orders' => 5]))->get();

        $this->assertCount(1, $matched);
        $this->assertSame('subscribed', $matched->first()->consent_status);
    }

    public function test_min_orders_filters(): void
    {
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 2]);
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 5]);
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 9]);

        $this->assertSame(2, $this->members->query($this->shop, $this->segment(['min_orders' => 5]))->count());
    }

    public function test_min_spend_cents_filters(): void
    {
        $this->contact(['consent_status' => 'subscribed', 'total_spend_cents' => 4_999]);
        $this->contact(['consent_status' => 'subscribed', 'total_spend_cents' => 5_000]);
        $this->contact(['consent_status' => 'subscribed', 'total_spend_cents' => 50_000]);

        $this->assertSame(2, $this->members->query($this->shop, $this->segment(['min_spend_cents' => 5_000]))->count());
    }

    public function test_tag_filters(): void
    {
        $this->contact(['consent_status' => 'subscribed', 'tags' => ['vip', 'wholesale']]);
        $this->contact(['consent_status' => 'subscribed', 'tags' => ['regular']]);
        $this->contact(['consent_status' => 'subscribed', 'tags' => null]);

        $matched = $this->members->query($this->shop, $this->segment(['tag' => 'vip']))->get();

        $this->assertCount(1, $matched);
        $this->assertContains('vip', $matched->first()->tags);
    }

    public function test_combined_criteria_apply_together(): void
    {
        $winner = $this->contact([
            'consent_status' => 'subscribed', 'orders_count' => 5, 'total_spend_cents' => 20_000, 'tags' => ['vip'],
        ]);
        // Each of the following fails exactly one criterion.
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 1, 'total_spend_cents' => 20_000, 'tags' => ['vip']]);
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 5, 'total_spend_cents' => 100, 'tags' => ['vip']]);
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 5, 'total_spend_cents' => 20_000, 'tags' => ['other']]);

        $matched = $this->members->query($this->shop, $this->segment([
            'min_orders' => 3, 'min_spend_cents' => 10_000, 'tag' => 'vip',
        ]))->get();

        $this->assertCount(1, $matched);
        $this->assertSame($winner->id, $matched->first()->id);
    }

    public function test_empty_criteria_matches_all_subscribed(): void
    {
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 0, 'total_spend_cents' => 0]);
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 0, 'total_spend_cents' => 0]);
        $this->contact(['consent_status' => 'unsubscribed']);

        $this->assertSame(2, $this->members->query($this->shop, $this->segment([]))->count());
    }

    public function test_never_returns_another_shops_contacts(): void
    {
        $this->contact(['consent_status' => 'subscribed', 'orders_count' => 10]);

        $otherShop = Shop::factory()->create();
        Contact::factory()->create(['shop_id' => $otherShop->id, 'consent_status' => 'subscribed', 'orders_count' => 10]);

        $matched = $this->members->query($this->shop, $this->segment(['min_orders' => 5]))->get();

        $this->assertCount(1, $matched);
        $this->assertSame($this->shop->id, $matched->first()->shop_id);
    }
}
