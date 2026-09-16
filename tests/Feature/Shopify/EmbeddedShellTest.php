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
    }

    public function test_the_shop_admin_may_frame_the_app(): void
    {
        $this->get("/?shop={$this->shopDomain}&host=YWRtaW4&embedded=1&id_token=abc")
            ->assertOk()
            ->assertHeader(
                'Content-Security-Policy',
                "frame-ancestors https://{$this->shopDomain} https://admin.shopify.com;",
            );
    }

    public function test_shell_loads_app_bridge_with_the_api_key(): void
    {
        $response = $this->get("/?shop={$this->shopDomain}")->assertOk();

        $response->assertSee('<meta name="shopify-api-key" content="test-api-key">', false);
        $response->assertSee('<script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>', false);

        // App Bridge has to be the first script on the page.
        $html = $response->getContent();
        $this->assertSame(
            strpos($html, '<script'),
            strpos($html, '<script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"'),
        );
    }

    public function test_nested_app_paths_serve_the_shell(): void
    {
        $this->get("/app/inbox/123?shop={$this->shopDomain}")
            ->assertOk()
            ->assertSee('app-bridge.js', false)
            ->assertHeader(
                'Content-Security-Policy',
                "frame-ancestors https://{$this->shopDomain} https://admin.shopify.com;",
            );
    }

    public function test_unknown_or_missing_shop_cannot_frame_the_app(): void
    {
        foreach (['/', '/?shop=evil.example.com', '/?shop=https://evil.com/x.myshopify.com', '/?shop[]=a'] as $uri) {
            $this->get($uri)
                ->assertOk()
                ->assertHeader('Content-Security-Policy', "frame-ancestors 'none';");
        }
    }

    public function test_shell_is_stateless(): void
    {
        $response = $this->get("/?shop={$this->shopDomain}")->assertOk();

        $this->assertSame([], $response->headers->getCookies());
    }
}
