<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Mandatory GDPR webhooks. Logs carry ids only, never customer PII.
 */
class ComplianceWebhookController extends Controller
{
    /**
     * customers/data_request — a customer asked the merchant for their data.
     *
     * Phase 2 (Contacts/Conversations tables): collect this customer's
     * contacts, conversations and messages and provide them to the merchant.
     */
    public function customersDataRequest(Request $request): Response
    {
        Log::info('Shopify compliance webhook: customers/data_request', [
            'shop' => $request->attributes->get('shop_domain'),
            'data_request_id' => $request->input('data_request.id'),
            'customer_id' => $request->input('customer.id'),
        ]);

        return response()->noContent(200);
    }

    /**
     * customers/redact — delete a customer's data.
     *
     * Phase 2 (Contacts/Conversations tables): delete this customer's
     * contact, conversations and messages for the shop.
     */
    public function customersRedact(Request $request): Response
    {
        Log::info('Shopify compliance webhook: customers/redact', [
            'shop' => $request->attributes->get('shop_domain'),
            'customer_id' => $request->input('customer.id'),
            'orders_to_redact' => count((array) $request->input('orders_to_redact', [])),
        ]);

        return response()->noContent(200);
    }

    /**
     * shop/redact — sent 48 hours after uninstall: delete everything for the shop.
     * Herald tables reference shops.id with cascading deletes.
     */
    public function shopRedact(Request $request): Response
    {
        $domain = $request->attributes->get('shop_domain');

        $deleted = Shop::query()->where('domain', $domain)->delete();

        Log::info('Shopify compliance webhook: shop/redact', [
            'shop' => $domain,
            'deleted' => $deleted > 0,
        ]);

        return response()->noContent(200);
    }
}
