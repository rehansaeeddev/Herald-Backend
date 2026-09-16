<?php

namespace App\Http\Middleware;

use App\Services\Shopify\ShopDomain;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects webhooks that weren't signed by Shopify. The HMAC is computed over
 * the raw request body with the app's client secret.
 *
 * On success the shop domain is available as $request->attributes->get('shop_domain').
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
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $shop = ShopDomain::sanitize($request->header('X-Shopify-Shop-Domain'));

        if ($shop === null) {
            return response()->json(['message' => 'Invalid shop domain.'], 400);
        }

        $request->attributes->set('shop_domain', $shop);

        return $next($request);
    }
}
