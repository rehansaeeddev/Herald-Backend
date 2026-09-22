<?php

namespace Tests\Feature\Ai;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class AiStatusTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopify();
        Http::preventStrayRequests();
    }

    private function configureAi(?string $key = 'test-ai-key'): void
    {
        config([
            'ai.base_url' => 'https://ai.test/v1',
            'ai.api_key' => $key,
            'ai.model' => 'test-model',
        ]);
    }

    public function test_status_requires_a_session_token(): void
    {
        $this->getJson('/api/ai/status')
            ->assertUnauthorized()
            ->assertHeader('X-Shopify-Retry-Invalid-Session-Request', '1');
    }

    public function test_status_reports_enabled_and_model_when_configured(): void
    {
        $this->installedShop();
        $this->configureAi();

        $this->withToken($this->sessionToken())
            ->getJson('/api/ai/status')
            ->assertOk()
            ->assertExactJson(['enabled' => true, 'model' => 'test-model']);

        // Reporting status must never call the provider.
        Http::assertNothingSent();
    }

    public function test_status_reports_disabled_without_a_key(): void
    {
        $this->installedShop();
        $this->configureAi(key: null);

        $this->withToken($this->sessionToken())
            ->getJson('/api/ai/status')
            ->assertOk()
            ->assertExactJson(['enabled' => false, 'model' => null]);
    }

    public function test_status_never_exposes_the_key(): void
    {
        $this->installedShop();
        $this->configureAi(key: 'super-secret-key');

        $response = $this->withToken($this->sessionToken())->getJson('/api/ai/status');

        $this->assertStringNotContainsString('super-secret-key', $response->getContent());
    }
}
