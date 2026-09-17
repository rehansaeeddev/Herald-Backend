<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;

/**
 * Too many template test-sends for a shop in the rate-limit window. Surfaced as
 * 429 {code:"rate_limited", retry_after:<seconds>}.
 */
class TestSendThrottled extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Too many test messages. Please wait a moment and try again.');
    }
}
