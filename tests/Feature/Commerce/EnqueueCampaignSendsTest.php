<?php

namespace Tests\Feature\Commerce;

use App\Enums\TemplateStatus;
use App\Jobs\EnqueueCampaignSends;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Shop;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EnqueueCampaignSendsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_enqueues_a_row_per_subscriber_without_calling_whatsapp(): void
    {
        Http::preventStrayRequests(); // the job only writes rows

        $shop = Shop::factory()->create();
        Contact::factory()->subscribed()->count(3)->create(['shop_id' => $shop->id]);
        Contact::factory()->unsubscribed()->create(['shop_id' => $shop->id]);
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'template_name' => 'seasonal_sale']);

        $runAt = now()->addDay()->startOfSecond();
        (new EnqueueCampaignSends($campaign, $runAt, 'en_US'))->handle();

        $rows = $shop->scheduledSends()->where('campaign_id', $campaign->id)->get();
        $this->assertCount(3, $rows);
        $this->assertTrue($rows->every(fn ($r) => $r->status === 'pending' && $r->kind === 'campaign_send' && $r->is_marketing));
        $this->assertTrue($rows->every(fn ($r) => $r->run_at->equalTo($runAt)));
        $this->assertTrue($rows->every(fn ($r) => $r->expires_at->equalTo($runAt->copy()->addHours(24))));

        // Idempotent: running again enqueues nobody twice.
        (new EnqueueCampaignSends($campaign, $runAt, 'en_US'))->handle();
        $this->assertSame(3, $shop->scheduledSends()->where('campaign_id', $campaign->id)->count());
    }

    public function test_it_resolves_variables_onto_each_row(): void
    {
        Http::preventStrayRequests();

        $shop = Shop::factory()->create(['name' => 'Demo Store']);
        $body = 'Hi {{first_name}}, your code is {{code}}';
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 'winback', 'language' => 'en_US',
            'category' => 'marketing', 'status' => TemplateStatus::Approved,
            'body' => $body, 'components' => [['type' => 'BODY', 'text' => $body]],
        ]);
        $named = Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'name' => 'Ali Ahmed']);
        $nameless = Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'name' => null]);

        $campaign = Campaign::factory()->create([
            'shop_id' => $shop->id,
            'template_name' => 'winback',
            'template_variables' => [
                'first_name' => ['source' => 'contact_field', 'field' => 'first_name'],
                'code' => ['source' => 'fixed', 'value' => 'EID20'],
            ],
            'variable_fallback' => 'there',
        ]);

        (new EnqueueCampaignSends($campaign, now(), 'en_US'))->handle();

        $rows = $shop->scheduledSends()->where('campaign_id', $campaign->id)->get();
        $this->assertSame(['Ali', 'EID20'], $rows->firstWhere('contact_id', $named->id)->variables);
        $this->assertSame(['there', 'EID20'], $rows->firstWhere('contact_id', $nameless->id)->variables);
    }

    public function test_a_cancelled_campaign_enqueues_nothing(): void
    {
        Http::preventStrayRequests();

        $shop = Shop::factory()->create();
        Contact::factory()->subscribed()->count(3)->create(['shop_id' => $shop->id]);
        // Cancelled between dispatch and run — the job must not create rows.
        $campaign = Campaign::factory()->create(['shop_id' => $shop->id, 'status' => 'cancelled', 'template_name' => 'seasonal_sale']);

        (new EnqueueCampaignSends($campaign, now(), 'en_US'))->handle();

        $this->assertSame(0, $shop->scheduledSends()->where('campaign_id', $campaign->id)->count());
    }
}
