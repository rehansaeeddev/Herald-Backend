<?php

use App\Http\Controllers\EmbeddedAppController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Embedded app shell
|--------------------------------------------------------------------------
|
| The page Shopify admin loads in its iframe. Loaded from bootstrap/app.php
| WITHOUT the "web" group: no session, cookies or CSRF (cookies don't work
| in the iframe). Only shopify.frame (CSP frame-ancestors) is applied.
|
| Shopify opens the app at "/", but the React SPA is mounted under the "/app"
| basename — so "/" is redirected to "/app", keeping the WHOLE query string
| (host, shop, embedded, id_token, hmac) that App Bridge needs to boot. Every
| "/app/*" path (including deep links and hard refreshes) serves the same shell;
| React Router takes over from there.
|
*/

Route::get('/', function (Request $request) {
    // Raw QUERY_STRING keeps the params in their original order and encoding
    // (getQueryString() would alphabetise them); pass the whole thing through.
    $query = (string) $request->server('QUERY_STRING');

    return redirect('/app'.($query !== '' ? '?'.$query : ''));
});

Route::get('/app/{path?}', EmbeddedAppController::class)->where('path', '.*');
