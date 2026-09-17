<?php

namespace Tests\Feature\Shopify;

use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class EmbeddedShellTest extends TestCase
{
    use InteractsWithShopify;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopify();
        $this->writeFakeBuild();
    }

    protected function tearDown(): void
    {
        $this->removeFakeBuild();

        parent::tearDown();
    }

    /** Simulate the frontend build the Herald repo copies into public/app. */
    private function writeFakeBuild(): void
    {
        @mkdir(public_path('app/.vite'), 0777, true);
        file_put_contents(public_path('app/.vite/manifest.json'), json_encode([
            'app/main.tsx' => ['file' => 'assets/app-abc123.js', 'css' => ['assets/app-abc123.css']],
        ]));
        file_put_contents(public_path('app/build-info.json'), json_encode(['sha' => 'fe12abc']));
    }

    private function removeFakeBuild(): void
    {
        @unlink(public_path('app/.vite/manifest.json'));
        @unlink(public_path('app/build-info.json'));
        @rmdir(public_path('app/.vite'));
        @rmdir(public_path('app'));
    }

    public function test_root_redirects_to_app_preserving_the_query_string(): void
    {
        $query = "host=YWRtaW4&shop={$this->shopDomain}&embedded=1&id_token=abc&hmac=def";

        $this->get("/?{$query}")->assertRedirect("/app?{$query}");
    }

    public function test_the_shell_renders_the_frontend_build(): void
    {
        $response = $this->get("/app?shop={$this->shopDomain}&host=YWRtaW4&embedded=1&id_token=abc")
            ->assertOk()
            ->assertHeader(
                'Content-Security-Policy',
                "frame-ancestors https://{$this->shopDomain} https://admin.shopify.com;",
            );

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $response->assertSee('<meta name="shopify-api-key" content="test-api-key">', false);
        $response->assertSee('<meta name="herald-frontend" content="fe12abc">', false);
        $response->assertSee('<meta name="herald-backend"', false);
        $response->assertSee('<script type="module" src="/app/assets/app-abc123.js"></script>', false);
        $response->assertSee('<link rel="stylesheet" href="/app/assets/app-abc123.css">', false);
        $response->assertSee('<div id="root"></div>', false);

        // App Bridge has to be the first script on the page (before the SPA bundle).
        $html = $response->getContent();
        $this->assertSame(
            strpos($html, '<script'),
            strpos($html, '<script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"'),
        );
    }

    public function test_a_missing_build_returns_503_not_a_blank_page(): void
    {
        $this->removeFakeBuild();

        $response = $this->get("/app?shop={$this->shopDomain}")
            ->assertStatus(503)
            ->assertSee('Frontend build not found — run npm run build in the Herald repo');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_nested_app_paths_serve_the_shell(): void
    {
        $this->get("/app/inbox/123?shop={$this->shopDomain}")
            ->assertOk()
            ->assertSee('app-bridge.js', false)
            ->assertSee('<div id="root"></div>', false)
            ->assertHeader(
                'Content-Security-Policy',
                "frame-ancestors https://{$this->shopDomain} https://admin.shopify.com;",
            );
    }

    public function test_unknown_or_missing_shop_cannot_frame_the_app(): void
    {
        foreach (['/app', '/app?shop=evil.example.com', '/app?shop=https://evil.com/x.myshopify.com', '/app?shop[]=a'] as $uri) {
            $this->get($uri)
                ->assertOk()
                ->assertHeader('Content-Security-Policy', "frame-ancestors 'none';");
        }
    }

    public function test_shell_is_stateless(): void
    {
        $response = $this->get("/app?shop={$this->shopDomain}")->assertOk();

        $this->assertSame([], $response->headers->getCookies());
    }
}
