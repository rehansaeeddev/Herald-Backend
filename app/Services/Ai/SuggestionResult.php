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
            return self::handoff('Model returned invalid JSON.');
        }

        $confidence = (float) data_get($data, 'confidence', 0.0);

        $reason = data_get($data, 'reason');
        $reason = is_string($reason) ? trim($reason) : null;

        return new self(
            reply: trim((string) data_get($data, 'reply', '')),
            confidence: max(0.0, min(1.0, $confidence)),
            // filter_var so a model that returns "false"/"true"/0/1 (not a real
            // boolean) still maps correctly; anything unrecognised → false.
            handoff: filter_var(data_get($data, 'handoff', false), FILTER_VALIDATE_BOOL),
            reason: $reason === '' ? null : $reason,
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
            reason: $reason,
        );
    }
}
