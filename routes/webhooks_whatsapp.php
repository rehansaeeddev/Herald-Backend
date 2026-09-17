<?php

use App\Http\Controllers\Webhooks\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| WhatsApp (Meta) webhook (/webhooks/whatsapp)
|--------------------------------------------------------------------------
|
| Separate from the Shopify webhooks: GET is the subscription challenge (no
| signature), POST verifies X-Hub-Signature-256 via whatsapp.webhook.
|
*/

Route::get('whatsapp', [WhatsAppWebhookController::class, 'verify']);
Route::post('whatsapp', [WhatsAppWebhookController::class, 'handle'])->middleware('whatsapp.webhook');
