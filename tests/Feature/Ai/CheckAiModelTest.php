<?php

namespace Tests\Feature\Ai;

use App\Console\Commands\CheckAiModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckAiModelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        config(['ai.base_url' => 'https://ai.test/v1', 'ai.api_key' => 'k', 'ai.model' => 'good-model']);
    }

    private function fakeCatalogue(array $ids, int $status = 200): void
    {
        Http::fake(['https://ai.test/v1/models' => Http::response(
            ['data' => array_map(fn ($id) => ['id' => $id], $ids)], $status
        )]);
    }

    public function test_it_caches_ok_when_the_model_is_in_the_catalogue(): void
    {
        $this->fakeCatalogue(['good-model', 'another']);

        $this->artisan('ai:check-model')->assertSuccessful();

        $this->assertTrue(Cache::get(CheckAiModel::CACHE_KEY)['ok']);
    }

    public function test_it_caches_not_ok_when_the_model_is_missing(): void
    {
        config(['ai.model' => 'stale-model']);
        $this->fakeCatalogue(['another', 'yet-another']);

        $this->artisan('ai:check-model')->assertSuccessful();

        $this->assertFalse(Cache::get(CheckAiModel::CACHE_KEY)['ok']);
    }

    public function test_a_catalogue_failure_keeps_the_previous_status(): void
    {
        Cache::put(CheckAiModel::CACHE_KEY, ['ok' => true, 'checked_at' => now()->toIso8601String()], now()->addDay());
        $this->fakeCatalogue([], 500);

        $this->artisan('ai:check-model')->assertSuccessful();

        // A transient failure must not false-alarm — the prior status stands.
        $this->assertTrue(Cache::get(CheckAiModel::CACHE_KEY)['ok']);
    }

    public function test_not_configured_forgets_the_cache(): void
    {
        config(['ai.api_key' => null]);
        Cache::put(CheckAiModel::CACHE_KEY, ['ok' => true, 'checked_at' => now()->toIso8601String()], now()->addDay());
        Http::preventStrayRequests();

        $this->artisan('ai:check-model')->assertSuccessful();

        $this->assertNull(Cache::get(CheckAiModel::CACHE_KEY));
    }
}
