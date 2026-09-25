<?php

namespace App\Services\Ai;

/**
 * One reply suggestion, as the model returned it.
 *
 * This class decides nothing. It parses the model's JSON and keeps the
 * values in sane bounds. Business rules — such as forcing a handoff below
 * a confidence threshold — live in the service, not here.
 */
final readonly class SuggestionResult
{
    /**
     * The closed set of handoff/outcome reason codes. Never free text — a
     * free-text reason would carry the shopper's own words straight into our
     * logs, breaking the no-customer-content-in-logs rule. Kept in sync with the
     * prompt in ReplySuggester.
     */
    public const REASONS = [
        'missing_fact', 'forbidden_topic', 'unclear_language', 'unclear_request',
        'human_requested', 'escalation', 'injection_attempt', 'provider_error',
    ];

    /** Safe fallback when a handoff carries no recognised reason code. */
    private const REASON_DEFAULT = 'escalation';

    public function __construct(
        public string $reply,
        public float $confidence,
        public bool $handoff,
        public ?string $reason = null,
    ) {}

    /**
     * Build a result from the raw JSON content the model returned.
     *
     * Unusable JSON is not an exception: it becomes a handoff, so a bad
     * model response degrades into "let a human answer" instead of a 500.
     */
    public static function fromModelJson(string $content): self
    {
        $data = json_decode($content, true);

        if (! is_array($data)) {
            return self::handoff('provider_error');
        }

        $confidence = (float) data_get($data, 'confidence', 0.0);
        // filter_var so a model that returns "false"/"true"/0/1 (not a real
        // boolean) still maps correctly; anything unrecognised → false.
        $handoff = filter_var(data_get($data, 'handoff', false), FILTER_VALIDATE_BOOL);

        return new self(
            reply: trim((string) data_get($data, 'reply', '')),
            confidence: max(0.0, min(1.0, $confidence)),
            handoff: $handoff,
            reason: self::normalizeReason(data_get($data, 'reason'), $handoff),
        );
    }

    /**
     * Hand the conversation to a human: no draft, no confidence.
     * Used when parsing fails or the model is unavailable.
     */
    public static function handoff(string $reason): self
    {
        return new self(
            reply: '',
            confidence: 0.0,
            handoff: true,
            reason: self::normalizeReason($reason, true),
        );
    }

    /**
     * Coerce a reason to a known code (or null). Free text and unknown codes are
     * dropped — never stored — so the shopper's own words can't reach our logs.
     * A handoff always keeps a code (the safe default when unrecognised).
     */
    private static function normalizeReason(mixed $raw, bool $handoff): ?string
    {
        $code = is_string($raw) ? strtolower(trim($raw)) : '';

        if (in_array($code, self::REASONS, true)) {
            return $code;
        }

        return $handoff ? self::REASON_DEFAULT : null;
    }
}
