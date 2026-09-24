<?php

namespace Tests\Feature\Shopify;

use Tests\TestCase;

/**
 * Guards that the Shopify API version can't drift between the two places that
 * must agree: the backend's `config/shopify.php` (the version every Admin API
 * call and webhook parse uses) and the app's `shopify.app.toml` `[webhooks]
 * api_version` (the version Shopify sends webhooks in). If they diverge, webhook
 * payloads and API responses can shape-mismatch — this fails first.
 *
 * The toml lives in the sibling frontend repo. When it isn't beside the backend
 * (a backend-only checkout), the test skips rather than false-fail.
 */
class ApiVersionAlignmentTest extends TestCase
{
    public function test_toml_webhook_api_version_matches_backend_config(): void
    {
        $toml = collect([
            base_path('../Herald/shopify.app.toml'),
            base_path('shopify.app.toml'),
        ])->first(fn (string $path): bool => is_file($path));

        if ($toml === null) {
            $this->markTestSkipped('shopify.app.toml not found beside the backend; drift can only be checked where both repos are present.');
        }

        $contents = (string) file_get_contents($toml);
        $this->assertSame(
            1,
            preg_match('/^\s*api_version\s*=\s*"([^"]+)"/m', $contents, $matches),
            'Could not read api_version from shopify.app.toml.',
        );

        $this->assertSame(
            config('shopify.api_version'),
            $matches[1],
            "shopify.app.toml api_version ({$matches[1]}) drifted from config/shopify.php (".config('shopify.api_version').'). Update both together.',
        );
    }
}
