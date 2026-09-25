<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Cloud API (Meta Graph API)
    |--------------------------------------------------------------------------
    |
    | The client talks to the Graph API using the per-shop token stored on the
    | WhatsApp connection. Bump the version deliberately when Meta ships a new
    | stable one (see the Graph API changelog); v26.0 was released 2026-07-29.
    |
    */

    'graph_base_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),

    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v26.0'),

    // Meta app credentials — used for OAuth (Embedded Signup code exchange,
    // debug_token, and the fb_exchange_token refresh). Not per-shop.
    'app_id' => env('WHATSAPP_APP_ID'),
    'app_secret' => env('WHATSAPP_APP_SECRET'),

    // Facebook Login for Business config id for WhatsApp Embedded Signup (the
    // one-click connect popup). Public-safe — the app id and this config id run
    // client-side in the FB SDK; only app_secret stays server-side. Surfaced to
    // the Connection page via GET /whatsapp/connection (signup.config_id).
    'embedded_signup_config_id' => env('META_CONFIG_ID'),

    // Verify token for Meta's webhook subscription (GET challenge).
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

    // Refresh a stored token when its real expiry is within this many days.
    'refresh_threshold_days' => (int) env('WHATSAPP_REFRESH_THRESHOLD_DAYS', 7),

    // Manual connect is a dev/testing tool (your own test number + Herald's
    // token). Merchants must use Embedded Signup, because webhooks follow the
    // app that owns the token. Off by default.
    'manual_connect_enabled' => (bool) env('WHATSAPP_MANUAL_CONNECT', false),

    'http_timeout' => (int) env('WHATSAPP_HTTP_TIMEOUT', 20),

    // Auto-reply with a confirmation when a STOP/START keyword changes a
    // contact's consent (item 25). Only fires on an actual change.
    'consent_autoreply' => (bool) env('WHATSAPP_CONSENT_AUTOREPLY', true),

    // Auto-reply acknowledging a COD YES/NO reply (item 30). Only on a change.
    'cod_autoreply' => (bool) env('WHATSAPP_COD_AUTOREPLY', true),

    // Calling (item 58). We don't offer voice/video calls — it's off by default
    // at Meta and we never enable it. If a `calls` webhook ever arrives we log it
    // (ids-only) and record the attempt; when auto_reply is on we also send one
    // "please message us" text per call so the caller isn't left hanging.
    // Off by default: opt in per deployment to avoid unexpected outbound sends.
    'calls' => [
        'auto_reply' => (bool) env('WHATSAPP_CALLS_AUTO_REPLY', false),
        // Blank → the lang string whatsapp.calls_unsupported.
        'auto_reply_message' => env('WHATSAPP_CALLS_AUTO_REPLY_MESSAGE'),
    ],

    // Hard ceiling for a media download (bytes). Meta's own max is 100 MB.
    'max_media_bytes' => (int) env('WHATSAPP_MAX_MEDIA_BYTES', 100 * 1024 * 1024),

    // Where inbound media is cached/archived (a config/filesystems.php disk name).
    // Local is fine for dev; PRODUCTION MUST set WHATSAPP_MEDIA_DISK=s3 (with the
    // AWS_* vars) — the app server's local disk does not survive a redeploy, and
    // item 53 archives media on receipt precisely so it isn't lost.
    'media_disk' => env('WHATSAPP_MEDIA_DISK', 'local'),

    // How long archived media is kept before the retention sweep deletes it
    // (item 53's whatsapp:prune-media) and marks those messages unavailable.
    // Bounds per-shop storage; Meta itself only keeps media ~30 days.
    'media_retention_days' => (int) env('WHATSAPP_MEDIA_RETENTION_DAYS', 90),

    // Scheduled-send queue worker (item 34).
    // A send's shelf life: enqueued run_at + this many hours (past it → cancelled).
    'send_ttl_hours' => (int) env('WHATSAPP_SEND_TTL_HOURS', 24),
    // Retry delays after a failed send attempt; when they run out the row fails.
    'send_backoff_minutes' => [5, 15, 45],
    // How far to push a send that can't go out yet (offline / reauth).
    'send_postpone_minutes' => (int) env('WHATSAPP_SEND_POSTPONE_MINUTES', 15),

];
