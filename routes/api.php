<?php

use App\Http\Controllers\Herald\ShopController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Herald API (/api/herald/*)
|--------------------------------------------------------------------------
|
| Called by the embedded app. Every route is authenticated with the Shopify
| session token; the current Shop is in $request->attributes->get('shop').
|
*/

Route::prefix('herald')
    ->middleware('shopify.session')
    ->group(function () {
        Route::get('shop', [ShopController::class, 'show']);
    });
