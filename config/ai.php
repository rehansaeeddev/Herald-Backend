<?php

return [

    /*
    |--------------------------------------------------------------------------
    | AI provider (OpenAI-compatible chat completions)
    |--------------------------------------------------------------------------
    |
    | Herald's AI talks to any OpenAI-compatible /chat/completions endpoint, so
    | the provider is a config swap, never a code change:
    |
    |   now   → Groq's free tier   (https://api.groq.com/openai/v1)
    |   later → a self-hosted model (e.g. vLLM) once volume justifies the GPUs
    |
    | Point AI_BASE_URL / AI_API_KEY / AI_MODEL at whichever one is live. The
    | key is read here only; it is never logged, echoed, or put in an exception.
    |
    */

    'base_url' => env('AI_BASE_URL', 'https://api.groq.com/openai/v1'),

    'api_key' => env('AI_API_KEY'),

    // The workhorse model — drafts customer replies. Groq default; swap freely.
    'model' => env('AI_MODEL', 'llama-3.3-70b-versatile'),

    // A smaller, cheaper model for high-volume, low-stakes calls (intent tags,
    // short classifications). Falls back to the main model when unset.
    'fast_model' => env('AI_FAST_MODEL', 'llama-3.1-8b-instant'),

    'http_timeout' => (int) env('AI_HTTP_TIMEOUT', 30),

    // Support replies want to stick to the facts we give the model, not invent —
    // so default to a low temperature. Callers may override per request.
    'temperature' => (float) env('AI_TEMPERATURE', 0.3),

    'max_tokens' => (int) env('AI_MAX_TOKENS', 512),

];
