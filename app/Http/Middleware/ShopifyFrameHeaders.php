<?php

namespace App\Http\Middleware;

use App\Services\Shopify\ShopDomain;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the merchant's own admin may frame the app (clickjacking protection,
 * required by the App Store).
 */
class ShopifyFrameHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $shop = ShopDomain::sanitize($request->query('shop'));

        $response->headers->set(
            'Content-Security-Policy',
            $shop !== null
                ? "frame-ancestors https://{$shop} https://admin.shopify.com;"
                : "frame-ancestors 'none';",
        );

        return $response;
    }
}
