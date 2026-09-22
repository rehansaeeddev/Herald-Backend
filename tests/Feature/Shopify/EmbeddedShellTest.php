<?php

namespace Tests\Feature\Shopify;

use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class EmbeddedShellTest extends TestCase
{
    use InteractsWithShopify;

    /**
     * A throwaway build directory. The controller reads the build via
     * config('herald.frontend_path'); pointing it here means the suite can
     * never read or delete a developer's real public/frontend build, even if
     * it crashes mid-run.
     */
    private string $buildDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopify();

        $this->buildDir = sys_get_temp_dir().'/herald-build-'.uniqid();
        config(['herald.frontend_path' => $this->buildDir]);

        $this->writeFakeBuild();
    }

    protected function tearDown(): void
    {
        $this->clearBuild();
        @rmdir($this->buildDir);

        parent::tearDown();
    }

    /** Simulate the frontend build the Herald repo copies into public/frontend. */
    private function writeFakeBuild(): void
    {
        @mkdir($this->buildDir, 0777, true);
        file_put_contents("{$this->buildDir}/manifest.json", json_encode([
            'app/main.tsx' => ['file' => 'assets/app-abc123.js', 'css' => ['assets/app-abc123.css']],
        ]));
        file_put_contents("{$this->buildDir}/build-info.json", json_encode(['sha' => 'fe12abc']));
    }

    /** Simulate a missing build (the 503 path). */
    private function clearBuild(): void
    {
        @unlink("{$this->buildDir}/manifest.json");
        @unlink("{$this->buildDir}/build-info.json");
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
        $response->assertSee('<script type="module" src="/frontend/assets/app-abc123.js"></script>', false);
        $response->assertSee('<link rel="stylesheet" href="/frontend/assets/app-abc123.css">', false);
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
        $this->clearBuild();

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

    public function test_without_a_valid_shop_only_shopify_may_still_frame_the_app(): void
    {
        // Deep-link loads and hard refreshes arrive without ?shop=, and a bad
        // value must not scope framing to itself. Both fall back to any Shopify
        // store + admin — never an arbitrary site (so evil.com still can't frame
        // it), and never 'none' (which refused legitimate Shopify framing).
        foreach (['/app', '/app?shop=evil.example.com', '/app?shop=https://evil.com/x.myshopify.com', '/app?shop[]=a'] as $uri) {
            $this->get($uri)
                ->assertOk()
                ->assertHeader('Content-Security-Policy', 'frame-ancestors https://*.myshopify.com https://admin.shopify.com;');
        }
    }

    public function test_shell_is_stateless(): void
    {
        $response = $this->get("/app?shop={$this->shopDomain}")->assertOk();

        $this->assertSame([], $response->headers->getCookies());
    }
}
