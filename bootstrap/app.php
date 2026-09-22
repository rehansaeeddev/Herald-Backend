<?php

use App\Http\Middleware\ShopifyFrameHeaders;
use App\Http\Middleware\VerifyShopifySessionToken;
use App\Http\Middleware\VerifyShopifyWebhook;
use App\Http\Middleware\VerifyWhatsAppWebhook;
use App\Services\Shopify\Exceptions\ShopifyReauthRequired;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // AI service: session-token'd like /api/herald/*, its own group.
            Route::middleware(['api', 'shopify.session'])
                ->prefix('api/ai')
                ->group(base_path('routes/ai.php'));

            // Shopify webhooks: stateless, verified by HMAC.
            Route::middleware(['api', 'shopify.webhook'])
                ->prefix('webhooks')
                ->group(base_path('routes/webhooks.php'));

            // WhatsApp (Meta) webhook: its own X-Hub-Signature-256 scheme.
            Route::middleware('api')
                ->prefix('webhooks')
                ->group(base_path('routes/webhooks_whatsapp.php'));

            // Embedded app shell: no session/cookies (runs in Shopify admin's iframe).
            Route::middleware('shopify.frame')
                ->group(base_path('routes/embedded.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind a TLS-terminating proxy (ngrok in dev, a load balancer in prod)
        // the app is reached over HTTPS but forwarded to us as plain HTTP. Trust
        // the proxy's X-Forwarded-* headers so generated URLs keep the original
        // https scheme — otherwise the "/" → "/app" redirect points at http://
        // and Shopify admin's https iframe refuses to load it ("refused to
        // connect"). No proxy (direct http://localhost:8000) sends no forwarded
        // headers, so local dev correctly stays http.
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'shopify.session' => VerifyShopifySessionToken::class,
            'shopify.webhook' => VerifyShopifyWebhook::class,
            'shopify.frame' => ShopifyFrameHeaders::class,
            'whatsapp.webhook' => VerifyWhatsAppWebhook::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'webhooks/*') || $request->expectsJson(),
        );

        // Expected when a token is revoked; App Bridge retries with a fresh session token.
        $exceptions->dontReport(ShopifyReauthRequired::class);

        $exceptions->render(function (ShopifyReauthRequired $e, Request $request) {
            if ($request->is('api/*')) {
                return VerifyShopifySessionToken::unauthorized('Shopify authorization expired.');
            }
        });
    })->create();
