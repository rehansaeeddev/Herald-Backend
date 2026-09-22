<?php

namespace App\Services\Ai\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The AI provider returned an error we didn't expect (a non-2xx with a body).
 *
 * Carries the HTTP status and the provider's own error text so callers can
 * branch, but NEVER the API key or the request body — nothing here is logged
 * or surfaced that could leak a secret.
 */
class AiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $providerError = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
