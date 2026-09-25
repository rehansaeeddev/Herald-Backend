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

    // The workhorse model — drafts customer replies. Must be a model the key's
    // account can access (a stale id 404s at call time — see the model health
    // check). Groq's gpt-oss-120b is a safe current default; swap freely.
    'model' => env('AI_MODEL', 'openai/gpt-oss-120b'),

    // A smaller, cheaper model for high-volume, low-stakes calls (intent tags,
    // short classifications). Falls back to the main model when unset.
    'fast_model' => env('AI_FAST_MODEL', 'openai/gpt-oss-20b'),

    'http_timeout' => (int) env('AI_HTTP_TIMEOUT', 30),

    // Support replies want to stick to the facts we give the model, not invent —
    // so default to a low temperature. Callers may override per request.
    'temperature' => (float) env('AI_TEMPERATURE', 0.3),

    'max_tokens' => (int) env('AI_MAX_TOKENS', 512),

    /*
    |--------------------------------------------------------------------------
    | Suggested replies (Inbox) — item 42
    |--------------------------------------------------------------------------
    |
    | Grounding is by context-injection (facts go straight into the prompt), so
    | these bound how much context we send and when a draft is trustworthy
    | enough to offer without flagging a human handoff.
    |
    */

    'suggest' => [
        // Below this the draft is kept but the result is flagged for a human.
        'min_confidence' => (float) env('AI_SUGGEST_MIN_CONFIDENCE', 0.6),
        // How many of the most recent thread messages to include as transcript.
        'thread_messages' => (int) env('AI_SUGGEST_THREAD_MESSAGES', 12),
        // How many of the customer's most recent orders to include as facts.
        'recent_orders' => (int) env('AI_SUGGEST_RECENT_ORDERS', 3),
        // Ceiling on the merchant FAQ text injected into the prompt — a giant FAQ
        // would bloat cost/latency and push the instructions out of attention.
        'max_faq_chars' => (int) env('AI_SUGGEST_MAX_FAQ_CHARS', 4000),
        // Ceiling on each transcript message included (a 4096-char message ×12
        // would dominate the prompt); enough to convey intent.
        'max_message_chars' => (int) env('AI_SUGGEST_MAX_MESSAGE_CHARS', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Live catalog grounding (price / stock answers)
    |--------------------------------------------------------------------------
    | On each reply the assistant searches the shop's catalog with the shopper's
    | latest message and injects the matches as allowed facts, so it can answer
    | price/stock from real data. Needs the read_products + read_inventory scopes;
    | without them the lookup returns nothing and the assistant hands off.
    */

    'products' => [
        'enabled' => (bool) env('AI_PRODUCTS_ENABLED', true),
        // How many matching products / variants-per-product to inject.
        'max_products' => (int) env('AI_PRODUCTS_MAX', 4),
        'max_variants' => (int) env('AI_PRODUCTS_MAX_VARIANTS', 5),
        // Cache a query's results this long (seconds) to bound Shopify API calls.
        'cache_ttl' => (int) env('AI_PRODUCTS_CACHE_TTL', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Offline auto-reply (item 42 stage 2)
    |--------------------------------------------------------------------------
    */

    'auto' => [
        // If a human agent replied within this many minutes, the bot stays out.
        'human_active_minutes' => (int) env('AI_AUTO_HUMAN_ACTIVE_MINUTES', 10),
        // The merchant's named confidence level → the numeric floor below which
        // the bot hands off instead of sending (never shown in the UI).
        'confidence_thresholds' => [
            'cautious' => 0.75,
            'balanced' => 0.6,
            'confident' => 0.45,
        ],
    ],

];
