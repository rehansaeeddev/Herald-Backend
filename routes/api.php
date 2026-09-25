<?php

use App\Http\Controllers\Herald\AnalyticsController;
use App\Http\Controllers\Herald\AutomationController;
use App\Http\Controllers\Herald\BillingController;
use App\Http\Controllers\Herald\CampaignController;
use App\Http\Controllers\Herald\CheckoutController;
use App\Http\Controllers\Herald\CommerceController;
use App\Http\Controllers\Herald\ContactController;
use App\Http\Controllers\Herald\CustomerController;
use App\Http\Controllers\Herald\DashboardController;
use App\Http\Controllers\Herald\InboxController;
use App\Http\Controllers\Herald\MediaController;
use App\Http\Controllers\Herald\OrderController;
use App\Http\Controllers\Herald\SegmentController;
use App\Http\Controllers\Herald\SettingsController;
use App\Http\Controllers\Herald\SetupController;
use App\Http\Controllers\Herald\ShopController;
use App\Http\Controllers\Herald\TemplateController;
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

        // Settings — the shop's settings hub (item 51), grouped by category. Reads/
        // writes existing whatsapp_connections columns; the connection itself stays
        // on Connection. Only editable categories accept a PATCH (sending, consent).
        Route::get('settings', [SettingsController::class, 'show']);
        Route::patch('settings/{category}', [SettingsController::class, 'update']);

        // Billing — Shopify Billing API (item 49). Plans live in config/herald.php.
        Route::get('billing', [BillingController::class, 'show']);
        Route::post('billing/subscribe', [BillingController::class, 'subscribe']);

        // Dashboard & activity feed data (item 35) — read-only. Metrics are
        // shop-scoped, date-ranged aggregates; the activity feed is cursor
        // paginated, category-filterable and exposes ids only (no PII).
        Route::get('dashboard/metrics', [DashboardController::class, 'metrics']);
        Route::get('dashboard/overview', [DashboardController::class, 'overview']);
        Route::get('dashboard/health', [DashboardController::class, 'health']);
        Route::get('activity', [DashboardController::class, 'activity']);

        // Analytics — daily time series over 7/30/90 days (item 52).
        Route::get('analytics', [AnalyticsController::class, 'index']);

        // Setup wizard status + persisted "skip" (item 37). Three real signals;
        // no fake checkmarks.
        Route::get('setup/status', [SetupController::class, 'status']);
        Route::post('setup/dismiss', [SetupController::class, 'dismiss']);

        // Inbox — read side (item 19a).
        Route::get('conversations', [InboxController::class, 'index']);
        Route::get('conversations/{conversation}', [InboxController::class, 'show']);
        // Inbox — write side (item 19b).
        Route::post('conversations', [InboxController::class, 'start']);
        Route::post('conversations/{conversation}/messages', [InboxController::class, 'reply']);
        Route::post('conversations/{conversation}/read', [InboxController::class, 'markRead']);
        Route::post('conversations/{conversation}/resolve', [InboxController::class, 'resolve']);
        Route::post('conversations/{conversation}/opt-in', [InboxController::class, 'optIn']);
        Route::post('conversations/{conversation}/ai-pause', [InboxController::class, 'aiPause']);

        // Media proxy (item 20).
        Route::get('media/{mediaId}', [MediaController::class, 'show']);

        // Shopify customer search (item 21).
        Route::get('customers/search', [CustomerController::class, 'search']);

        // Abandoned checkout — manual recovery (item 29).
        Route::post('checkouts/{checkout}/recover', [CheckoutController::class, 'recover']);

        // Carts & orders — read side (item 36). Lists are cursor-paginated; the
        // tab counts + headline numbers come from the metrics bundle.
        Route::get('commerce/checkouts', [CommerceController::class, 'checkouts']);
        Route::get('commerce/orders', [CommerceController::class, 'orders']);
        Route::get('commerce/metrics', [CommerceController::class, 'metrics']);
        // One-time carts + orders backfill from Shopify (item 28).
        Route::post('commerce/backfill', [CommerceController::class, 'backfill']);

        // Cash-on-delivery confirmation send (item 30). The YES/NO reply is
        // handled off the inbound webhook.
        Route::post('orders/{order}/cod/confirm', [OrderController::class, 'codConfirm']);

        // Automations — CRUD, configure, turn on/off, steps (item 31). Sends are
        // enqueued by AutomationScheduler off the order ingest, not from here.
        Route::get('automations', [AutomationController::class, 'index']);
        Route::post('automations', [AutomationController::class, 'store']);
        Route::get('automations/{automation}', [AutomationController::class, 'show']);
        Route::match(['put', 'patch'], 'automations/{automation}', [AutomationController::class, 'update']);
        Route::post('automations/{automation}/activate', [AutomationController::class, 'activate']);
        Route::post('automations/{automation}/pause', [AutomationController::class, 'pause']);
        Route::delete('automations/{automation}', [AutomationController::class, 'destroy']);

        // Segments — reusable, opted-in contact groups for campaigns (item 32).
        // Membership (subscribed-only) is computed by SegmentMembers from criteria;
        // counts are recomputed live wherever they're surfaced.
        Route::get('segments', [SegmentController::class, 'index']);
        Route::post('segments', [SegmentController::class, 'store']);
        Route::get('segments/{segment}', [SegmentController::class, 'show']);
        Route::get('segments/{segment}/members', [SegmentController::class, 'members']);
        Route::delete('segments/{segment}', [SegmentController::class, 'destroy']);

        // Campaigns — one-off broadcasts to a segment (item 33). Create/send/
        // schedule/cancel/delete. Sending only ENQUEUES scheduled_sends (via a
        // queued fan-out job); the SendQueue worker (item 34) does the sending.
        Route::get('campaigns', [CampaignController::class, 'index']);
        // Before {campaign} so "metrics" isn't captured as an id.
        Route::get('campaigns/metrics', [CampaignController::class, 'metrics']);
        Route::post('campaigns', [CampaignController::class, 'store']);
        Route::get('campaigns/{campaign}', [CampaignController::class, 'show']);
        Route::post('campaigns/{campaign}/send', [CampaignController::class, 'send']);
        Route::post('campaigns/{campaign}/schedule', [CampaignController::class, 'schedule']);
        Route::post('campaigns/{campaign}/cancel', [CampaignController::class, 'cancel']);
        Route::delete('campaigns/{campaign}', [CampaignController::class, 'destroy']);

        // Contacts — list, stats, bulk consent (item 23a).
        Route::get('contacts', [ContactController::class, 'index']);
        Route::get('contacts/stats', [ContactController::class, 'stats']);
        Route::post('contacts/consent', [ContactController::class, 'consent']);
        // Contacts — CSV import (item 23b).
        Route::post('contacts/import', [ContactController::class, 'import']);
        Route::get('contacts/imports/{import}', [ContactController::class, 'importStatus']);
        // Contact data export — fulfils a GDPR data request (item 24).
        Route::get('contacts/{contact}/export', [ContactController::class, 'export']);

        // WhatsApp message templates — read (item 22a) + write (item 22b).
        Route::get('templates', [TemplateController::class, 'index']);
        Route::post('templates/sync', [TemplateController::class, 'sync']);
        Route::post('templates', [TemplateController::class, 'store']);
        Route::get('templates/{template}', [TemplateController::class, 'show']);
        Route::match(['put', 'patch'], 'templates/{template}', [TemplateController::class, 'update']);
        Route::post('templates/{template}/submit', [TemplateController::class, 'submit']);
        Route::post('templates/{template}/test-send', [TemplateController::class, 'testSend']);
        Route::delete('templates/{template}', [TemplateController::class, 'destroy']);

        Route::get('whatsapp/connection', [WhatsAppConnectionController::class, 'show']);
        Route::get('whatsapp/test-numbers', [WhatsAppConnectionController::class, 'testNumbers']);
        Route::put('whatsapp/test-numbers', [WhatsAppConnectionController::class, 'setTestNumbers']);
        Route::post('whatsapp/connect/embedded', [WhatsAppConnectionController::class, 'connectEmbedded']);
        Route::post('whatsapp/connect/manual', [WhatsAppConnectionController::class, 'connectManual']);
        Route::post('whatsapp/connect/retry', [WhatsAppConnectionController::class, 'retry']);
        Route::post('whatsapp/connect/pin', [WhatsAppConnectionController::class, 'registerPin']);
        Route::post('whatsapp/test-message', [WhatsAppConnectionController::class, 'testMessage']);
        Route::delete('whatsapp/connection', [WhatsAppConnectionController::class, 'disconnect']);
    });
