<?php

namespace App\Services\Shopify\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A token request to Shopify (exchange or refresh) failed.
 * Messages never contain the client secret or any token.
 */
class ShopifyAuthException extends RuntimeException
{
    public static function fromResponse(Response $response): self
    {
        $parts = array_filter(
            [$response->json('error'), $response->json('error_description')],
            fn ($value) => is_string($value) && $value !== '',
        );

        $detail = $parts === [] ? '' : ': '.implode(' - ', $parts);

        return new self(
            sprintf('Shopify token request failed (HTTP %d)%s', $response->status(), $detail),
            $response->status(),
        );
    }

    /** 4xx: the grant itself was rejected (bad/expired token), not a Shopify outage. */
    public function isRejected(): bool
    {
        return $this->getCode() >= 400 && $this->getCode() < 500;
    }
}
