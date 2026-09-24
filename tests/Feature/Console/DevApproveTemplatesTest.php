<?php

namespace Tests\Feature\Console;

use App\Enums\TemplateStatus;
use App\Models\Shop;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevApproveTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_refuses_to_run_outside_local_and_development(): void
    {
        $this->app['env'] = 'production';
        $shop = Shop::factory()->create();
        $template = Template::factory()->create(['shop_id' => $shop->id, 'status' => TemplateStatus::Draft]);

        $this->artisan('herald:dev-approve-templates')->assertFailed();

        // The production DB is left untouched.
        $this->assertSame(TemplateStatus::Draft, $template->refresh()->status);
    }

    public function test_it_marks_templates_approved_in_local(): void
    {
        $this->app['env'] = 'local';
        $shop = Shop::factory()->create();
        $template = Template::factory()->create(['shop_id' => $shop->id, 'status' => TemplateStatus::Draft]);

        $this->artisan('herald:dev-approve-templates')->assertSuccessful();

        $this->assertSame(TemplateStatus::Approved, $template->refresh()->status);
    }
}
