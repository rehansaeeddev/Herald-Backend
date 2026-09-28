<?php

use App\Http\Controllers\Webhooks\AppWebhookController;
use App\Http\Controllers\Webhooks\CommerceWebhookController;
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

// Billing — Shopify tells us when a subscription activates, is cancelled, etc.
// (item 49). Add the topic to shopify.app.toml at deploy so Shopify sends it.
Route::post('app_subscriptions/update', [AppWebhookController::class, 'appSubscriptionUpdate']);

// Commerce ingest — one route per topic family (item 27).
Route::post('checkouts', [CommerceWebhookController::class, 'checkouts']); // checkouts/create + update
Route::post('orders', [CommerceWebhookController::class, 'orders']);       // orders/create + paid + updated

// Catalog mirror — keep local products/variants fresh (item 65).
Route::post('products', [CommerceWebhookController::class, 'products']);   // products/create + update + delete
Route::post('inventory', [CommerceWebhookController::class, 'inventory']); // inventory_levels/update

// Mandatory compliance (GDPR) webhooks.
Route::post('customers/data_request', [ComplianceWebhookController::class, 'customersDataRequest']);
Route::post('customers/redact', [ComplianceWebhookController::class, 'customersRedact']);
Route::post('shop/redact', [ComplianceWebhookController::class, 'shopRedact']);
