<?php

namespace App\Http\Middleware;

use App\Services\Shopify\Exceptions\InvalidSessionToken;
use App\Services\Shopify\Exceptions\ShopifyAuthException;
use App\Services\Shopify\ShopAuthenticator;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates requests from the embedded app with the Shopify session
 * token (no cookies — the app lives in Shopify admin's iframe).
 *
 * On success the Shop model is available as $request->attributes->get('shop').
 */
class VerifyShopifySessionToken
{
    public function __construct(private readonly ShopAuthenticator $authenticator) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Bearer header on fetch() calls; id_token query param on the first document load.
        $token = $request->bearerToken() ?: $request->query('id_token');

        if (! is_string($token) || $token === '') {
            return self::unauthorized('Missing session token.');
        }

        try {
            $shop = $this->authenticator->authenticate($token);
        } catch (InvalidSessionToken $e) {
            // The reason only (e.g. "Expired token"), never the token itself.
            Log::debug('Rejected Shopify session token', ['reason' => $e->getMessage()]);

            return self::unauthorized('Invalid session token.');
        } catch (ShopifyAuthException|LockTimeoutException $e) {
            report($e);

            return self::unauthorized('Could not authorize this shop with Shopify.');
        }

        $request->attributes->set('shop', $shop);

        return $next($request);
    }

    /**
     * 401 + this header makes App Bridge fetch a new session token and retry.
     */
    public static function unauthorized(string $message): JsonResponse
    {
        return response()->json(
            ['message' => $message],
            401,
            ['X-Shopify-Retry-Invalid-Session-Request' => '1'],
        );
    }
}
