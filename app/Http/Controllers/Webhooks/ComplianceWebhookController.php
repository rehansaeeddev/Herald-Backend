<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\Compliance\CustomerRedactor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Mandatory Shopify GDPR webhooks. The signature is already verified by the
 * shopify.webhook middleware, which stashes the sanitized shop domain. Every
 * log line and audit event carries ids/counts only — never a customer's name,
 * phone or email.
 */
class ComplianceWebhookController extends Controller
{
    public function __construct(private readonly CustomerRedactor $redactor) {}

    /**
     * customers/data_request — the customer asked the merchant for their data.
     * We record the request (ids only); the merchant fulfils it with the
     * per-contact export endpoint (GET /api/herald/contacts/{id}/export).
     */
    public function customersDataRequest(Request $request): Response
    {
        $shop = $this->shop($request);
        $contactIds = $shop ? $this->redactor->matchContacts($shop, $request->all())->pluck('id')->all() : [];

        $shop?->activityEvents()->create([
            'category' => 'system',
            'tone' => 'info',
            'text' => 'Customer data request received (GDPR).',
            'meta' => [
                'type' => 'gdpr_data_request',
                'data_request_id' => $request->input('data_request.id'),
                'contact_ids' => $contactIds,
            ],
        ]);

        Log::info('Shopify compliance webhook: customers/data_request', [
            'shop' => $request->attributes->get('shop_domain'),
            'data_request_id' => $request->input('data_request.id'),
            'contacts' => count($contactIds),
        ]);

        return response()->noContent(200);
    }

    /**
     * customers/redact — erase a customer's data. Deleting each matched contact
     * cascades to its conversations and messages.
     */
    public function customersRedact(Request $request): Response
    {
        $shop = $this->shop($request);
        $contacts = $shop ? $this->redactor->matchContacts($shop, $request->all()) : collect();
        $contactIds = $contacts->pluck('id')->all();

        foreach ($contacts as $contact) {
            $contact->delete(); // cascades conversations → messages
        }

        if ($shop !== null && $contactIds !== []) {
            $shop->activityEvents()->create([
                'category' => 'system',
                'tone' => 'warning',
                'text' => 'Redacted '.count($contactIds).' contact(s) for a GDPR request.',
                'meta' => ['type' => 'gdpr_redact', 'contact_ids' => $contactIds],
            ]);
        }

        // TODO (Phase 3, orders): also delete this customer's orders and cancel
        // their pending sends once those tables exist.

        Log::info('Shopify compliance webhook: customers/redact', [
            'shop' => $request->attributes->get('shop_domain'),
            'redacted' => count($contactIds),
            'orders_to_redact' => count((array) $request->input('orders_to_redact', [])),
        ]);

        return response()->noContent(200);
    }

    /**
     * shop/redact — sent 48 hours after uninstall: delete everything for the shop.
     * Deleting the Shop cascades every child table; we first sweep any leftover
     * import files off disk (the DB rows cascade, the files would not).
     */
    public function shopRedact(Request $request): Response
    {
        $domain = $request->attributes->get('shop_domain');
        $shop = Shop::query()->where('domain', $domain)->first();

        if ($shop !== null) {
            $shop->contactImports()
                ->whereNotNull('file_path')
                ->pluck('file_path')
                ->each(fn ($path) => Storage::delete($path));

            $shop->delete();
        }

        Log::info('Shopify compliance webhook: shop/redact', [
            'shop' => $domain,
            'deleted' => $shop !== null,
        ]);

        return response()->noContent(200);
    }

    private function shop(Request $request): ?Shop
    {
        return Shop::query()
            ->where('domain', $request->attributes->get('shop_domain'))
            ->first();
    }
}
