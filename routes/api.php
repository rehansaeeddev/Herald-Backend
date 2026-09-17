<?php

use App\Http\Controllers\Herald\InboxController;
use App\Http\Controllers\Herald\ShopController;
use App\Http\Controllers\Herald\WhatsAppConnectionController;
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

        // Inbox — read side (item 19a).
        Route::get('conversations', [InboxController::class, 'index']);
        Route::get('conversations/{conversation}', [InboxController::class, 'show']);
        // Inbox — reply (item 19b).
        Route::post('conversations/{conversation}/messages', [InboxController::class, 'reply']);

        Route::get('whatsapp/connection', [WhatsAppConnectionController::class, 'show']);
        Route::post('whatsapp/connect/embedded', [WhatsAppConnectionController::class, 'connectEmbedded']);
        Route::post('whatsapp/connect/manual', [WhatsAppConnectionController::class, 'connectManual']);
        Route::post('whatsapp/connect/retry', [WhatsAppConnectionController::class, 'retry']);
        Route::delete('whatsapp/connection', [WhatsAppConnectionController::class, 'disconnect']);
    });
