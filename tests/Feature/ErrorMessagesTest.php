<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * Guards lang/en/errors.php: every error `code` the API can return must have a
 * merchant-facing message, so a new code can never ship with a raw key like
 * "errors.foo" leaking to the UI. Codes are discovered from the source, so a new
 * one is caught automatically.
 */
class ErrorMessagesTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function apiErrorCodes(): array
    {
        $codes = [];

        foreach (glob(app_path('Http/Controllers/Herald/*.php')) as $file) {
            $source = (string) file_get_contents($file);

            // $this->error('code', ...) and $this->fieldError('code', ...)
            preg_match_all("/->(?:field)?error\(\s*'([a-z_]+)'/", $source, $viaHelper);
            // Inline responses: 'code' => 'literal_code'
            preg_match_all("/'code'\s*=>\s*'([a-z_]+)'/", $source, $viaInline);

            $codes = array_merge($codes, $viaHelper[1], $viaInline[1]);
        }

        return array_values(array_unique($codes));
    }

    public function test_every_api_error_code_has_a_merchant_message(): void
    {
        $codes = $this->apiErrorCodes();
        $this->assertNotEmpty($codes, 'No error codes were discovered — the scan regex is probably broken.');

        foreach ($codes as $code) {
            $this->assertTrue(
                Lang::has("errors.{$code}"),
                "Error code '{$code}' has no message — add errors.{$code} to lang/en/errors.php.",
            );
            $this->assertNotSame(
                "errors.{$code}",
                __("errors.{$code}"),
                "errors.{$code} resolved to the raw key instead of a message.",
            );
        }
    }

    public function test_every_scheduled_send_outcome_has_a_label_and_detail(): void
    {
        $send = (array) trans('errors.send');
        $this->assertNotEmpty($send);

        // Every outcome the queue worker (item 34) can stamp on a row.
        $outcomes = [
            'sent', 'pending', 'quiet_hours', 'not_connected', 'reauth_required', 'expired',
            'cart_recovered', 'consent_withdrawn', 'campaign_cancelled', 'template_not_approved',
            'ambiguous_timeout', 'send_failed',
        ];
        foreach ($outcomes as $outcome) {
            $this->assertArrayHasKey($outcome, $send, "errors.send is missing the '{$outcome}' outcome.");
        }

        foreach ($send as $key => $entry) {
            $this->assertIsArray($entry, "errors.send.{$key} must be a label/detail array.");
            $this->assertNotSame('', trim((string) ($entry['label'] ?? '')), "errors.send.{$key} needs a label.");
            $this->assertNotSame('', trim((string) ($entry['detail'] ?? '')), "errors.send.{$key} needs a detail.");
        }
    }
}
