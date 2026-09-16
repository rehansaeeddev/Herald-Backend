<?php

use App\Http\Controllers\EmbeddedAppController;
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
*/

Route::get('/', EmbeddedAppController::class);
Route::get('/app/{path?}', EmbeddedAppController::class)->where('path', '.*');
