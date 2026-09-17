<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies Meta's X-Hub-Signature-256 (HMAC-SHA256 of the raw body with the
 * app secret). Fails closed: a missing secret or signature is rejected — unlike
 * the Node app, which skipped the check when the secret was absent.
 */
class VerifyWhatsAppWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('whatsapp.app_secret');
        $signature = $request->header('X-Hub-Signature-256');

        if (blank($secret) || blank($signature)) {
            return response('', 403);
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), (string) $secret);

        if (! hash_equals($expected, (string) $signature)) {
            return response('', 403);
        }

        return $next($request);
    }
}
