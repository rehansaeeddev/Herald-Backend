<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Shopify app credentials
    |--------------------------------------------------------------------------
    |
    | Client ID / secret from the Partner dashboard (same values the Node app
    | used as SHOPIFY_API_KEY / SHOPIFY_API_SECRET).
    |
    */

    'api_key' => env('SHOPIFY_API_KEY', ''),

    'api_secret' => env('SHOPIFY_API_SECRET', ''),

    /*
    |--------------------------------------------------------------------------
    | Admin API version
    |--------------------------------------------------------------------------
    |
    | One version for the whole backend. Use the latest *stable* quarterly
    | release (YYYY-01/04/07/10) and bump it deliberately.
    |
    */

    'api_version' => env('SHOPIFY_API_VERSION', '2026-07'),

    // read_products + read_inventory let the AI assistant answer live price and
    // stock questions from the catalog (grounded, never invented). A scope change
    // requires merchants to re-consent — handled by the app/scopes_update webhook.
    'scopes' => env('SHOPIFY_SCOPES', 'read_customers,read_orders,read_products,read_inventory'),

    // Local product-catalog mirror (item 65). Webhooks keep it live; the delta
    // reconcile re-pulls anything changed in this many days to heal a dropped
    // webhook (overlap is fine — the upsert is idempotent + stale-guarded).
    'catalog' => [
        'reconcile_lookback_days' => (int) env('CATALOG_RECONCILE_LOOKBACK_DAYS', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Expiring offline tokens
    |--------------------------------------------------------------------------
    |
    | Offline access tokens expire after ~1 hour and are renewed with a refresh
    | token (valid ~90 days). The backend refreshes them automatically.
    |
    */

    'expiring_offline_tokens' => (bool) env('SHOPIFY_EXPIRING_OFFLINE_TOKENS', true),

    // Seconds of clock skew tolerated when checking session token exp/nbf.
    'session_token_leeway' => 10,

    // Refresh an access token this many seconds before it actually expires.
    'refresh_margin' => 60,

    'http_timeout' => 20,

];
