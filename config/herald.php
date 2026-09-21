<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Frontend build location
    |--------------------------------------------------------------------------
    |
    | Absolute path to the directory the Herald frontend repo copies its Vite
    | build into (manifest.json + build-info.json + assets). The embedded shell
    | reads the manifest from here. It defaults to public/frontend, which is the
    | path the assets are also served from (/frontend/*); override it only if you
    | relocate the build, and keep the static-serving path in step.
    |
    | Tests point this at a temp directory so they can never read or delete a
    | developer's real build.
    |
    */

    'frontend_path' => env('HERALD_FRONTEND_PATH', public_path('frontend')),

    /*
    |--------------------------------------------------------------------------
    | Billing
    |--------------------------------------------------------------------------
    |
    | Plans are defined HERE (not hardcoded in the UI). The list is empty until
    | pricing is finalised — while it's empty the Billing page shows an honest
    | "not available yet" state and no subscription can be started. Each plan:
    |   [
    |     'key' => 'growth', 'name' => 'Growth',
    |     'amount' => 29.0, 'currency' => 'USD',
    |     'interval' => 'EVERY_30_DAYS', // or 'ANNUAL'
    |     'trial_days' => 7,
    |     'conversation_limit' => 1000,  // null = unmetered (not enforced yet)
    |   ]
    |
    | 'test' defaults to TRUE so a real card is never charged in dev/CI; set
    | HERALD_BILLING_TEST=false in production to bill for real.
    |
    */

    'billing' => [
        'plans' => [],
        'test' => (bool) env('HERALD_BILLING_TEST', true),
    ],

];
