<?php

namespace App\Services\Ai;

use App\Services\Ai\Exceptions\AiException;
use App\Services\Ai\Exceptions\AiUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Low-level transport to an OpenAI-compatible /chat/completions endpoint
 * (Groq now, a self-hosted model later — see config/ai.php).
 *
 * This is the ONE place a request goes out and an error is mapped, so the
 * API key stays here: it is sent as a bearer token and never logged, echoed,
 * or placed in an exception message.
 */
class ChatClient
{
    private string $baseUrl;

    private ?string $apiKey;

    private string $model;

    private ?string $fastModel;

    private int $timeout;

    private float $temperature;

    private int $maxTokens;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('ai.base_url'), '/');
        $this->apiKey = ($k = config('ai.api_key')) !== null ? (string) $k : null;
        $this->model = (string) config('ai.model');
        $this->fastModel = ($f = config('ai.fast_model')) !== null ? (string) $f : null;
        $this->timeout = (int) config('ai.http_timeout', 30);
        $this->temperature = (float) config('ai.temperature', 0.3);
        $this->maxTokens = (int) config('ai.max_tokens', 512);
    }

    /** True once a base URL, key and model are all set — otherwise the AI is off. */
    public function configured(): bool
    {
        return $this->baseUrl !== '' && filled($this->apiKey) && $this->model !== '';
    }

    /** The model that would answer a normal request (never the key). */
    public function model(): string
    {
        return $this->model;
    }

    /**
     * The model ids the configured key can access, or null if the catalogue
     * couldn't be fetched — so callers can tell "the model is missing" from "we
     * couldn't check". The key stays here, as with every other call.
     *
     * @return list<string>|null
     */
    public function availableModels(): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        try {
            $response = Http::baseUrl($this->baseUrl)
                ->withToken((string) $this->apiKey)
                ->acceptJson()
                ->timeout($this->timeout)
                ->get('/models');
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        return collect($response->json('data') ?? [])
            ->pluck('id')
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->values()
            ->all();
    }

    /**
     * Run one chat completion.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array{model?: string, fast?: bool, temperature?: float, max_tokens?: int, response_format?: array<string, mixed>}  $opts
     *
     * @throws AiUnavailable Not configured, or the provider couldn't be reached.
     * @throws AiException The provider returned an unexpected error.
     */
    public function chat(array $messages, array $opts = []): ChatResult
    {
        if (! $this->configured()) {
            throw new AiUnavailable('The AI provider is not configured.');
        }

        $model = $opts['model']
            ?? (($opts['fast'] ?? false) ? ($this->fastModel ?: $this->model) : $this->model);

        $payload = array_filter([
            'model' => $model,
            'messages' => $messages,
            'temperature' => $opts['temperature'] ?? $this->temperature,
            'max_tokens' => $opts['max_tokens'] ?? $this->maxTokens,
            'response_format' => $opts['response_format'] ?? null,
        ], fn ($v) => $v !== null);

        try {
            $response = Http::baseUrl($this->baseUrl)
                ->withToken((string) $this->apiKey)
                ->acceptJson()
                ->timeout($this->timeout)
                ->post('/chat/completions', $payload);
        } catch (ConnectionException $e) {
            // Network-level failure — degrade gracefully, don't 500.
            throw new AiUnavailable('Could not reach the AI provider.', previous: $e);
        }

        if (! $response->successful()) {
            // Surface the provider's own message and status, never our key.
            $providerError = (string) ($response->json('error.message') ?? $response->json('message') ?? '');
            $status = $response->status();

            // 429/5xx are transient — treat as "unavailable" so callers can fall back.
            $class = ($status === 429 || $status >= 500) ? AiUnavailable::class : AiException::class;

            throw new $class(
                "The AI provider returned HTTP {$status}.",
                httpStatus: $status,
                providerError: $providerError !== '' ? $providerError : null,
            );
        }

        return ChatResult::fromResponse((array) $response->json());
    }
}
