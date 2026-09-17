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

    'http_timeout' => (int) env('WHATSAPP_HTTP_TIMEOUT', 20),

    // Hard ceiling for a media download (bytes). Meta's own max is 100 MB.
    'max_media_bytes' => (int) env('WHATSAPP_MAX_MEDIA_BYTES', 100 * 1024 * 1024),

];
