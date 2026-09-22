<?php

namespace App\Services\Ai;

/**
 * A single chat completion, parsed from an OpenAI-compatible response.
 */
readonly class ChatResult
{
    public function __construct(
        public string $text,
        public ?string $model = null,
        public ?string $finishReason = null,
        public ?int $promptTokens = null,
        public ?int $completionTokens = null,
    ) {}

    /**
     * @param  array<string, mixed>  $body  The provider's JSON response.
     */
    public static function fromResponse(array $body): self
    {
        return new self(
            text: trim((string) data_get($body, 'choices.0.message.content', '')),
            model: ($m = data_get($body, 'model')) !== null ? (string) $m : null,
            finishReason: ($f = data_get($body, 'choices.0.finish_reason')) !== null ? (string) $f : null,
            promptTokens: ($p = data_get($body, 'usage.prompt_tokens')) !== null ? (int) $p : null,
            completionTokens: ($c = data_get($body, 'usage.completion_tokens')) !== null ? (int) $c : null,
        );
    }
}
