<?php

namespace Tests\Feature\Dashboard;

use App\Models\Checkout;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class DashboardMetricsTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    // A fixed window and three probe dates: one inside, two outside.
    private string $from = '2026-01-01';

    private string $to = '2026-01-31';

    private Carbon $inRange;

    private Carbon $before;

    private Carbon $after;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();

        $this->inRange = Carbon::parse('2026-01-15 12:00:00');
        $this->before = Carbon::parse('2025-12-15 12:00:00');
        $this->after = Carbon::parse('2026-02-15 12:00:00');
    }

    private function req(string $uri): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson("/api/herald/{$uri}");
    }

    private function metrics(): TestResponse
    {
        return $this->req("dashboard/metrics?from={$this->from}&to={$this->to}");
    }

    public function test_metrics_are_grouped_shop_scoped_and_range_filtered(): void
    {
        $shop = $this->installedShop();
        $other = Shop::factory()->create();

        $this->seedConversations($shop);
        $this->seedContacts($shop);
        $this->seedCheckouts($shop);
        $this->seedCodOrders($shop);
        $this->seedMessages($shop);

        // A whole second shop's worth of in-range data that must never leak in.
        $this->seedConversations($other);
        $this->seedContacts($other);
        $this->seedCheckouts($other);
        $this->seedCodOrders($other);
        $this->seedMessages($other);

        $this->metrics()
            ->assertOk()
            ->assertJsonPath('range.from', $this->from)
            ->assertJsonPath('range.to', $this->to)
            // Conversations: 3 created in range (2 unread), 1 after range excluded.
            ->assertJsonPath('conversations.total', 3)
            ->assertJsonPath('conversations.unread', 2)
            // Contacts grouped by consent (in range only).
            ->assertJsonPath('contacts.subscribed', 2)
            ->assertJsonPath('contacts.unsubscribed', 1)
            ->assertJsonPath('contacts.none', 1)
            // Recovered carts + summed revenue (1000 + 2500), open/after excluded.
            ->assertJsonPath('carts.recovered', 2)
            ->assertJsonPath('carts.recovered_revenue_cents', 3500)
            // COD orders grouped by cod_status; non-COD and after-range excluded.
            ->assertJsonPath('cod_orders.pending', 1)
            ->assertJsonPath('cod_orders.confirmed', 2)
            ->assertJsonPath('cod_orders.declined', 1)
            // Outbound messages grouped by status; inbound and before-range excluded.
            ->assertJsonPath('messages.sent', 2)
            ->assertJsonPath('messages.delivered', 1)
            ->assertJsonPath('messages.read', 1)
            ->assertJsonPath('messages.failed', 1);
    }

    public function test_metrics_include_inbound_count_and_current_open_conversations(): void
    {
        $shop = $this->installedShop();

        // Current open conversations are a LIVE count (not range-filtered): one open,
        // one resolved. Only the open one counts.
        $open = Conversation::factory()->create(['shop_id' => $shop->id, 'status' => 'open', 'created_at' => $this->before]);
        Conversation::factory()->create(['shop_id' => $shop->id, 'status' => 'resolved', 'created_at' => $this->inRange]);

        $inbound = fn (Carbon $at) => Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $open->id, 'direction' => 'inbound', 'created_at' => $at,
        ]);
        $inbound($this->inRange);
        $inbound($this->inRange);
        $inbound($this->before); // out of range — excluded
        Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $open->id, 'direction' => 'outbound', 'created_at' => $this->inRange,
        ]); // outbound — not an inbound reply

        $this->metrics()
            ->assertOk()
            ->assertJsonPath('messages.inbound', 2)
            ->assertJsonPath('conversations.open', 1);
    }

    public function test_defaults_to_the_last_30_days_when_no_range_given(): void
    {
        $shop = $this->installedShop();

        // now() is inside a default (last 30 days) window; 60 days ago is not.
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'created_at' => now()->subDay()]);
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'created_at' => now()->subDays(60)]);

        $this->req('dashboard/metrics')
            ->assertOk()
            ->assertJsonPath('contacts.subscribed', 1);
    }

    public function test_rejects_a_malformed_date(): void
    {
        $this->installedShop();

        $this->req('dashboard/metrics?from=15-01-2026')
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_date')
            ->assertJsonPath('field', 'from');
    }

    public function test_rejects_a_backwards_range(): void
    {
        $this->installedShop();

        $this->req('dashboard/metrics?from=2026-02-01&to=2026-01-01')
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_range')
            ->assertJsonPath('field', 'to');
    }

    // ---- seed helpers ------------------------------------------------------

    private function seedConversations(Shop $shop): void
    {
        Conversation::factory()->create(['shop_id' => $shop->id, 'unread' => true, 'created_at' => $this->inRange]);
        Conversation::factory()->create(['shop_id' => $shop->id, 'unread' => true, 'created_at' => $this->inRange]);
        Conversation::factory()->create(['shop_id' => $shop->id, 'unread' => false, 'created_at' => $this->inRange]);
        Conversation::factory()->create(['shop_id' => $shop->id, 'unread' => true, 'created_at' => $this->after]);
    }

    private function seedContacts(Shop $shop): void
    {
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'created_at' => $this->inRange]);
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'created_at' => $this->inRange]);
        Contact::factory()->unsubscribed()->create(['shop_id' => $shop->id, 'created_at' => $this->inRange]);
        Contact::factory()->create(['shop_id' => $shop->id, 'consent_status' => 'none', 'created_at' => $this->inRange]);
        // Out of range — excluded.
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'created_at' => $this->before]);
    }

    private function seedCheckouts(Shop $shop): void
    {
        Checkout::factory()->recovered()->create([
            'shop_id' => $shop->id, 'total_cents' => 1000, 'recovered_at' => $this->inRange,
        ]);
        Checkout::factory()->recovered()->create([
            'shop_id' => $shop->id, 'total_cents' => 2500, 'recovered_at' => $this->inRange,
        ]);
        // Still open (never recovered) — excluded even though it's in the window.
        Checkout::factory()->create(['shop_id' => $shop->id, 'total_cents' => 9000]);
        // Recovered but after the window — excluded.
        Checkout::factory()->recovered()->create([
            'shop_id' => $shop->id, 'total_cents' => 9999, 'recovered_at' => $this->after,
        ]);
    }

    private function seedCodOrders(Shop $shop): void
    {
        Order::factory()->cod()->create(['shop_id' => $shop->id, 'cod_status' => 'pending', 'processed_at' => $this->inRange]);
        Order::factory()->cod()->create(['shop_id' => $shop->id, 'cod_status' => 'confirmed', 'processed_at' => $this->inRange]);
        Order::factory()->cod()->create(['shop_id' => $shop->id, 'cod_status' => 'confirmed', 'processed_at' => $this->inRange]);
        Order::factory()->cod()->create(['shop_id' => $shop->id, 'cod_status' => 'declined', 'processed_at' => $this->inRange]);
        // Not COD — excluded.
        Order::factory()->create(['shop_id' => $shop->id, 'processed_at' => $this->inRange]);
        // COD but after the window — excluded.
        Order::factory()->cod()->create(['shop_id' => $shop->id, 'cod_status' => 'confirmed', 'processed_at' => $this->after]);
    }

    private function seedMessages(Shop $shop): void
    {
        // Host thread sits before the window so it never inflates conversation counts.
        $convo = Conversation::factory()->create(['shop_id' => $shop->id, 'unread' => false, 'created_at' => $this->before]);

        $make = function (string $direction, string $status, Carbon $at) use ($shop, $convo): void {
            Message::factory()->create([
                'shop_id' => $shop->id,
                'conversation_id' => $convo->id,
                'direction' => $direction,
                'status' => $status,
                'created_at' => $at,
            ]);
        };

        $make('outbound', 'sent', $this->inRange);
        $make('outbound', 'sent', $this->inRange);
        $make('outbound', 'delivered', $this->inRange);
        $make('outbound', 'read', $this->inRange);
        $make('outbound', 'failed', $this->inRange);
        // Inbound — excluded from outbound status counts.
        $make('inbound', 'received', $this->inRange);
        // Outbound but before the window — excluded.
        $make('outbound', 'sent', $this->before);
    }
}
