<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\HandleCatalogWebhook;
use App\Jobs\IngestCommerceWebhook;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Shopify checkout/order webhooks (item 27). The signature is already verified by
 * the shopify.webhook middleware. We queue the ingest and return 200 immediately,
 * so a slow ingest can't make Shopify retry. One handler per topic family; the
 * topic (create/update/paid/updated) doesn't change the logic.
 */
class CommerceWebhookController extends Controller
{
    public function checkouts(Request $request): Response
    {
        IngestCommerceWebhook::dispatch('checkout', $this->shopDomain($request), $request->all());

        return response()->noContent(200);
    }

    public function orders(Request $request): Response
    {
        IngestCommerceWebhook::dispatch('order', $this->shopDomain($request), $request->all());

        return response()->noContent(200);
    }

    /** products/create + products/update + products/delete — keeps the catalog mirror fresh. */
    public function products(Request $request): Response
    {
        $kind = str_contains((string) $request->header('X-Shopify-Topic'), 'delete') ? 'delete' : 'upsert';
        HandleCatalogWebhook::dispatch($kind, $this->shopDomain($request), $request->all());

        return response()->noContent(200);
    }

    /** inventory_levels/update — a variant's stock changed. */
    public function inventory(Request $request): Response
    {
        HandleCatalogWebhook::dispatch('inventory', $this->shopDomain($request), $request->all());

        return response()->noContent(200);
    }

    private function shopDomain(Request $request): string
    {
        return (string) $request->attributes->get('shop_domain');
    }
}
