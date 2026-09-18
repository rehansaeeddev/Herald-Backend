<?php

namespace App\Http\Middleware;

use App\Models\Shop;
use App\Models\WebhookRejection;
use App\Services\Shopify\ShopDomain;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects webhooks that weren't signed by Shopify. The HMAC is computed over
 * the raw request body with the app's client secret.
 *
 * On success the shop domain is available as $request->attributes->get('shop_domain').
 *
 * Two health signals are recorded here for the dashboard, both throttled at the
 * database so a high-volume shop never means a write per webhook:
 *   - a verified webhook stamps shops.last_webhook_received_at (delivery works);
 *   - a failed HMAC from a KNOWN shop appends a webhook_rejections row (a wrong
 *     app secret fails every real delivery — the one thing that sees that outage).
 */
class VerifyShopifyWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('shopify.api_secret');
        $signature = $request->header('X-Shopify-Hmac-Sha256');

        if ($secret === '' || ! is_string($signature) || $signature === '') {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true));

        if (! hash_equals($expected, $signature)) {
            $this->recordRejection($request);

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $shop = ShopDomain::sanitize($request->header('X-Shopify-Shop-Domain'));

        if ($shop === null) {
            return response()->json(['message' => 'Invalid shop domain.'], 400);
        }

        $request->attributes->set('shop_domain', $shop);

        $this->stampDelivery($shop, $request->header('X-Shopify-Topic'));

        return $next($request);
    }

    /**
     * Record that a verified webhook arrived, but at most once a minute per shop.
     * The conditional WHERE is the throttle: it matches no rows when we stamped
     * within the last minute, so a burst of orders is a single UPDATE, not one
     * per event. An unknown shop matches nothing and writes nothing.
     */
    private function stampDelivery(string $shopDomain, ?string $topic): void
    {
        Shop::query()
            ->where('domain', $shopDomain)
            ->where(function ($query) {
                $query->whereNull('last_webhook_received_at')
                    ->orWhere('last_webhook_received_at', '<', now()->subMinute());
            })
            ->update([
                'last_webhook_received_at' => now(),
                'last_webhook_topic' => is_string($topic) ? $topic : null,
            ]);
    }

    /**
     * Record an HMAC failure — but only for an installed shop (random-domain junk
     * resolves to nothing and is dropped) and at most once a minute per shop (a
     * flood can't balloon the table). The shop-domain header is unverified at this
     * point, so this is a signal, not proof: the dashboard alarms only when no
     * valid webhook has verified since, so targeted spam at a live shop stays noise.
     */
    private function recordRejection(Request $request): void
    {
        $shopDomain = ShopDomain::sanitize($request->header('X-Shopify-Shop-Domain'));

        if ($shopDomain === null) {
            return;
        }

        $shop = Shop::query()->where('domain', $shopDomain)->first(['id']);

        if ($shop === null) {
            return;
        }

        $recentlyRecorded = WebhookRejection::query()
            ->where('shop_id', $shop->id)
            ->where('created_at', '>', now()->subMinute())
            ->exists();

        if ($recentlyRecorded) {
            return;
        }

        WebhookRejection::create([
            'shop_id' => $shop->id,
            'topic' => $request->header('X-Shopify-Topic'),
        ]);
    }
}
