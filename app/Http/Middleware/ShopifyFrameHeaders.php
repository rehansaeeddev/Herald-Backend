<?php

namespace App\Http\Middleware;

use App\Services\Shopify\ShopDomain;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only Shopify may frame the app (clickjacking protection, required by the App
 * Store). When the request carries a valid ?shop= we scope framing to that one
 * store; but deep-link loads and hard refreshes (e.g. /app/connection) arrive
 * without it, so we fall back to any Shopify store + admin rather than 'none' —
 * 'none' refuses the frame outright ("refused to connect"), yet still lets no
 * arbitrary site in, so it bought no security and only broke navigation.
 */
class ShopifyFrameHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $shop = ShopDomain::sanitize($request->query('shop'));

        $frameAncestors = $shop !== null
            ? "https://{$shop} https://admin.shopify.com"
            : 'https://*.myshopify.com https://admin.shopify.com';

        $response->headers->set('Content-Security-Policy', "frame-ancestors {$frameAncestors};");

        return $response;
    }
}
