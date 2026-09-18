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

];
