<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Shop;
use App\Services\Compliance\CustomerRedactor;
use App\Services\WhatsApp\MediaStore;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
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
    public function __construct(
        private readonly CustomerRedactor $redactor,
        private readonly MediaStore $media,
    ) {}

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
        $payload = $request->all();

        $contacts = $shop ? $this->redactor->matchContacts($shop, $payload) : collect();
        $checkouts = $shop ? $this->redactor->matchCheckouts($shop, $payload) : collect();
        $orders = $shop ? $this->redactor->matchOrders($shop, $payload) : collect();

        // Erase each contact's cached WhatsApp media from disk BEFORE the rows
        // cascade away — once the messages are gone we've lost the media ids.
        if ($shop !== null) {
            $this->forgetContactMedia($shop, $contacts);
        }

        // Deleting a contact cascades its conversations, messages and any pending
        // scheduled_sends (contact_id FK). Checkouts and orders are deleted too.
        foreach ($contacts as $contact) {
            $contact->delete();
        }
        foreach ($checkouts as $checkout) {
            $checkout->delete();
        }
        foreach ($orders as $order) {
            $order->delete();
        }

        $contactIds = $contacts->pluck('id')->all();
        if ($shop !== null && ($contactIds !== [] || $checkouts->isNotEmpty() || $orders->isNotEmpty())) {
            $shop->activityEvents()->create([
                'category' => 'system',
                'tone' => 'warning',
                'text' => 'Redacted customer data for a GDPR request.',
                'meta' => [
                    'type' => 'gdpr_redact',
                    'contact_ids' => $contactIds,
                    'checkouts' => $checkouts->count(),
                    'orders' => $orders->count(),
                ],
            ]);
        }

        Log::info('Shopify compliance webhook: customers/redact', [
            'shop' => $request->attributes->get('shop_domain'),
            'contacts' => count($contactIds),
            'checkouts' => $checkouts->count(),
            'orders' => $orders->count(),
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

            // Sweep every cached WhatsApp media file for the shop in one call.
            $this->media->forgetShop($shop->id);

            $shop->delete();
        }

        Log::info('Shopify compliance webhook: shop/redact', [
            'shop' => $domain,
            'deleted' => $shop !== null,
        ]);

        return response()->noContent(200);
    }

    /**
     * Delete the cached media files for the given contacts' inbound messages.
     * Call before the contacts are deleted, while their message rows still exist.
     *
     * @param  Collection<int, Contact>  $contacts
     */
    private function forgetContactMedia(Shop $shop, Collection $contacts): void
    {
        if ($contacts->isEmpty()) {
            return;
        }

        $conversationIds = $shop->conversations()
            ->whereIn('contact_id', $contacts->pluck('id'))
            ->pluck('id');

        if ($conversationIds->isEmpty()) {
            return;
        }

        $shop->messages()
            ->whereIn('conversation_id', $conversationIds)
            ->whereNotNull('media_id')
            ->pluck('media_id')
            ->unique()
            ->each(fn (string $mediaId) => $this->media->forget($shop->id, $mediaId));
    }

    private function shop(Request $request): ?Shop
    {
        return Shop::query()
            ->where('domain', $request->attributes->get('shop_domain'))
            ->first();
    }
}
