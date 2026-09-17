<?php

namespace App\Services\WhatsApp\Concerns;

use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Shared Graph API plumbing: URL building plus the single request/error-mapping
 * path. The connection service (item 17) and template service (item 22) reuse
 * this so error handling stays in one place.
 */
trait InteractsWithGraphApi
{
    /** Build a Graph API URL for a path under the configured version. */
    protected function graphUrl(string $path): string
    {
        return rtrim((string) config('whatsapp.graph_base_url'), '/')
            .'/'.trim((string) config('whatsapp.graph_version'), '/')
            .'/'.ltrim($path, '/');
    }

    /**
     * Run a Graph API request and map any failure to a WhatsApp exception.
     *
     * @param  callable(): Response  $perform
     * @return array<string, mixed>
     *
     * @throws WhatsAppApiException|WhatsAppReauthRequired
     */
    protected function graphRequest(callable $perform): array
    {
        try {
            $response = $perform();
        } catch (ConnectionException $e) {
            throw new WhatsAppApiException(
                'Could not reach the WhatsApp Cloud API: '.$e->getMessage(),
                previous: $e,
            );
        }

        // Branch on Meta's error object, not just the HTTP status: token errors
        // (code 190/0) must map to reauth whatever status they arrive with.
        if (filled($response->json('error'))) {
            throw $this->mapError($response);
        }

        if (! $response->successful()) {
            throw $this->mapError($response);
        }

        return (array) $response->json();
    }

    /** Turn a Meta error response into the appropriate exception. */
    protected function mapError(Response $response): WhatsAppApiException
    {
        $error = (array) $response->json('error', []);
        $code = isset($error['code']) ? (int) $error['code'] : null;
        $details = data_get($error, 'error_data.details');
        $fbtrace = isset($error['fbtrace_id']) ? (string) $error['fbtrace_id'] : null;
        $message = (string) ($error['message'] ?? "WhatsApp Cloud API returned HTTP {$response->status()}.");

        // An invalid/expired token is code 190 (or 0) regardless of HTTP status.
        $class = in_array($code, [190, 0], true)
            ? WhatsAppReauthRequired::class
            : WhatsAppApiException::class;

        return new $class($message, $response->status(), $code, $details, $fbtrace);
    }
}
