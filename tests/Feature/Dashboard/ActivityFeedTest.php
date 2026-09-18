<?php

namespace Tests\Feature\Dashboard;

use App\Models\Contact;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class ActivityFeedTest extends TestCase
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

    public function test_cursor_paginates_newest_first_and_is_shop_scoped(): void
    {
        $shop = $this->installedShop();
        $other = Shop::factory()->create();

        // Five events for this shop, ascending in time (id 1 oldest → id 5 newest).
        $ids = [];
        foreach (range(1, 5) as $i) {
            $ids[$i] = $shop->activityEvents()->create([
                'category' => 'system',
                'tone' => 'info',
                'text' => "event {$i}",
                'created_at' => Carbon::parse('2026-01-01')->addMinutes($i),
            ])->id;
        }

        // Another shop's event must never appear.
        $foreign = $other->activityEvents()->create(['category' => 'system', 'tone' => 'info', 'text' => 'foreign']);

        $first = $this->req('activity?per_page=2')->assertOk();
        $first->assertJsonCount(2, 'data');
        // Newest first: event 5 then event 4.
        $first->assertJsonPath('data.0.id', $ids[5]);
        $first->assertJsonPath('data.1.id', $ids[4]);

        $cursor = $first->json('meta.next_cursor');
        $this->assertNotNull($cursor);

        $second = $this->req('activity?per_page=2&cursor='.urlencode($cursor))->assertOk();
        $second->assertJsonCount(2, 'data');
        $second->assertJsonPath('data.0.id', $ids[3]);
        $second->assertJsonPath('data.1.id', $ids[2]);

        // No page contains the other shop's event.
        $returned = array_merge(
            array_column($first->json('data'), 'id'),
            array_column($second->json('data'), 'id'),
        );
        $this->assertNotContains($foreign->id, $returned);
    }

    public function test_filters_by_category(): void
    {
        $shop = $this->installedShop();

        $shop->activityEvents()->create(['category' => 'send', 'tone' => 'success', 'text' => 'a send']);
        $shop->activityEvents()->create(['category' => 'send', 'tone' => 'success', 'text' => 'another send']);
        $shop->activityEvents()->create(['category' => 'system', 'tone' => 'info', 'text' => 'a system event']);

        $res = $this->req('activity?category=send')->assertOk();

        $res->assertJsonCount(2, 'data');
        foreach ($res->json('data') as $event) {
            $this->assertSame('send', $event['category']);
        }
    }

    public function test_filters_by_contact_id_via_event_meta(): void
    {
        $shop = $this->installedShop();
        $contact = Contact::factory()->create(['shop_id' => $shop->id]);
        $other = Contact::factory()->create(['shop_id' => $shop->id]);

        $shop->activityEvents()->create(['category' => 'reply', 'tone' => 'info', 'text' => 'theirs', 'meta' => ['contact_id' => $contact->id]]);
        $shop->activityEvents()->create(['category' => 'send', 'tone' => 'success', 'text' => 'theirs too', 'meta' => ['contact_id' => $contact->id]]);
        $shop->activityEvents()->create(['category' => 'send', 'tone' => 'success', 'text' => 'someone else', 'meta' => ['contact_id' => $other->id]]);
        $shop->activityEvents()->create(['category' => 'system', 'tone' => 'info', 'text' => 'no contact']);

        $res = $this->req("activity?contact_id={$contact->id}")->assertOk();

        $res->assertJsonCount(2, 'data');
        foreach ($res->json('data') as $event) {
            $this->assertSame($contact->id, $event['meta']['contact_id']);
        }
    }

    public function test_a_non_numeric_contact_id_is_ignored_not_an_error(): void
    {
        $shop = $this->installedShop();
        $shop->activityEvents()->create(['category' => 'system', 'tone' => 'info', 'text' => 'an event']);

        // A junk contact filter returns the normal feed, never an empty/failed one.
        $this->req('activity?contact_id=abc')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_rejects_an_unknown_category(): void
    {
        $this->installedShop();

        $this->req('activity?category=bogus')
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_category')
            ->assertJsonPath('field', 'category');
    }

    public function test_feed_exposes_ids_only_never_personal_data(): void
    {
        $shop = $this->installedShop();

        // A real contact with obvious PII the feed must not surface.
        $contact = Contact::factory()->create([
            'shop_id' => $shop->id,
            'name' => 'Ali Ahmed',
            'phone' => '+923001234567',
            'email' => 'ali.ahmed@example.com',
        ]);

        // The event references the contact by id only, exactly as the app writes it.
        $shop->activityEvents()->create([
            'category' => 'system',
            'tone' => 'info',
            'text' => 'Contact opted in.',
            'meta' => ['type' => 'consent', 'contact_id' => $contact->id, 'consent' => 'subscribed'],
        ]);

        $res = $this->req('activity')->assertOk();

        // The payload carries the id but none of the personal fields.
        $res->assertJsonPath('data.0.meta.contact_id', $contact->id);
        $res->assertDontSee('Ali Ahmed');
        $res->assertDontSee('+923001234567');
        $res->assertDontSee('923001234567');
        $res->assertDontSee('ali.ahmed@example.com');

        // Each event only exposes the whitelisted keys.
        foreach ($res->json('data') as $event) {
            $this->assertSame(
                ['id', 'category', 'tone', 'text', 'meta', 'created_at'],
                array_keys($event),
            );
        }
    }
}
