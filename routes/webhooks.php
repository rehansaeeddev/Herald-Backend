<?php

use App\Http\Controllers\Webhooks\AppWebhookController;
use App\Http\Controllers\Webhooks\ComplianceWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Shopify webhooks (/webhooks/*)
|--------------------------------------------------------------------------
|
| Loaded from bootstrap/app.php with the "api" group + shopify.webhook
| (HMAC check). URIs match Herald's shopify.app.toml.
|
*/

Route::post('app/uninstalled', [AppWebhookController::class, 'uninstalled']);
Route::post('app/scopes_update', [AppWebhookController::class, 'scopesUpdate']);

// Mandatory compliance (GDPR) webhooks.
Route::post('customers/data_request', [ComplianceWebhookController::class, 'customersDataRequest']);
Route::post('customers/redact', [ComplianceWebhookController::class, 'customersRedact']);
Route::post('shop/redact', [ComplianceWebhookController::class, 'shopRedact']);
