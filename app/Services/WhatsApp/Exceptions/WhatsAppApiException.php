<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A WhatsApp Cloud API call failed. Carries Meta's error metadata so callers
 * can branch on it (e.g. back off on rate limits, requeue when the 24-hour
 * window has closed).
 */
class WhatsAppApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?int $metaCode = null,
        public readonly mixed $details = null,
        public readonly ?string $fbtraceId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** The 24-hour customer-service window has closed (Meta code 131047). */
    public function isWindowClosed(): bool
    {
        return $this->metaCode === 131047;
    }

    /**
     * The number's two-step verification PIN didn't match (Meta code 133005).
     * Not transient — retrying with the same wrong PIN can get the number
     * temporarily locked, so callers must stop and ask for the right PIN.
     */
    public function isPinMismatch(): bool
    {
        return $this->metaCode === 133005;
    }

    /** Meta is throttling us — back off and retry later. */
    public function isRateLimited(): bool
    {
        return in_array($this->metaCode, [130429, 131056, 80007], true);
    }
}
