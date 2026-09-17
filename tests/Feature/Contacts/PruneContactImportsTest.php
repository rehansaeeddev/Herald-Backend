<?php

namespace Tests\Feature\Contacts;

use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneContactImportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_prunes_import_records_older_than_30_days(): void
    {
        $shop = Shop::factory()->create();

        $old = $shop->contactImports()->create(['status' => 'completed']);
        $old->forceFill(['created_at' => now()->subDays(40)])->save();

        $recent = $shop->contactImports()->create(['status' => 'completed']);

        $this->artisan('contacts:prune-imports')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }
}
