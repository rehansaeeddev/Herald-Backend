<?php

namespace Tests\Feature\Ai;

use App\Services\Ai\ChatClient;
use App\Services\Ai\Exceptions\AiException;
use App\Services\Ai\Exceptions\AiUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatClientTest extends TestCase
{
    private const URL = 'https://ai.test/v1/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai.base_url' => 'https://ai.test/v1',
            'ai.api_key' => 'test-ai-key',
            'ai.model' => 'test-model',
            'ai.fast_model' => 'fast-model',
            'ai.temperature' => 0.3,
            'ai.max_tokens' => 512,
            'ai.http_timeout' => 30,
        ]);
    }

    /** @return list<array{role: string, content: string}> */
    private function messages(): array
    {
        return [
            ['role' => 'system', 'content' => 'You are helpful.'],
            ['role' => 'user', 'content' => 'Hi'],
        ];
    }

    public function test_chat_posts_openai_shape_and_returns_result(): void
    {
        Http::fake(['https://ai.test/*' => Http::response([
            'model' => 'test-model',
            'choices' => [['message' => ['content' => 'Hello!'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 3],
        ])]);

        $result = (new ChatClient)->chat($this->messages());

        $this->assertSame('Hello!', $result->text);
        $this->assertSame('test-model', $result->model);
        $this->assertSame('stop', $result->finishReason);
        $this->assertSame(12, $result->promptTokens);
        $this->assertSame(3, $result->completionTokens);

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === self::URL
            && $r->hasHeader('Authorization', 'Bearer test-ai-key')
            && $r['model'] === 'test-model'
            && $r['messages'][1]['content'] === 'Hi'
            && $r['temperature'] === 0.3
            && $r['max_tokens'] === 512);
    }

    public function test_fast_option_uses_the_fast_model(): void
    {
        Http::fake(['https://ai.test/*' => Http::response([
            'choices' => [['message' => ['content' => 'ok']]],
        ])]);

        (new ChatClient)->chat($this->messages(), ['fast' => true]);

        Http::assertSent(fn (Request $r) => $r['model'] === 'fast-model');
    }

    public function test_unconfigured_throws_unavailable_without_calling_the_provider(): void
    {
        config(['ai.api_key' => null]);
        Http::fake();

        $threw = false;
        try {
            (new ChatClient)->chat($this->messages());
        } catch (AiUnavailable) {
            $threw = true;
        }

        $this->assertTrue($threw, 'expected AiUnavailable');
        Http::assertNothingSent();
    }

    public function test_client_error_maps_to_ai_exception_without_leaking_the_key(): void
    {
        Http::fake(['https://ai.test/*' => Http::response([
            'error' => ['message' => 'model_not_found'],
        ], 400)]);

        try {
            (new ChatClient)->chat($this->messages());
            $this->fail('expected AiException');
        } catch (AiException $e) {
            // A 4xx (not 429) is a real error, not the transient "unavailable" case.
            $this->assertNotInstanceOf(AiUnavailable::class, $e);
            $this->assertSame(400, $e->httpStatus);
            $this->assertSame('model_not_found', $e->providerError);
            // The key must never appear in the message or its string form.
            $this->assertStringNotContainsString('test-ai-key', $e->getMessage());
            $this->assertStringNotContainsString('test-ai-key', (string) $e);
        }
    }

    public function test_rate_limit_and_server_errors_map_to_unavailable(): void
    {
        foreach ([429, 500, 503] as $status) {
            Http::fake(['https://ai.test/*' => Http::response(['error' => ['message' => 'x']], $status)]);

            $threw = false;
            try {
                (new ChatClient)->chat($this->messages());
            } catch (AiUnavailable) {
                $threw = true;
            }
            $this->assertTrue($threw, "expected AiUnavailable for HTTP {$status}");
        }
    }

    public function test_connection_failure_maps_to_unavailable(): void
    {
        Http::fake(fn () => throw new ConnectionException('network down'));

        $this->expectException(AiUnavailable::class);
        (new ChatClient)->chat($this->messages());
    }
}
