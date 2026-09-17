<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWhatsAppWebhook;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    /**
     * Meta's subscription challenge. PHP turns the "hub.*" query keys into
     * "hub_*". Replies with the challenge as plain text when the verify token
     * matches, otherwise 403.
     */
    public function verify(Request $request): Response
    {
        $verifyToken = (string) config('whatsapp.verify_token');

        if ($verifyToken !== ''
            && $request->query('hub_mode') === 'subscribe'
            && hash_equals($verifyToken, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'))
                ->header('Content-Type', 'text/plain');
        }

        return response('', 403);
    }

    /**
     * Signature already verified by middleware. Hand off to a queued job and
     * return 200 immediately so Meta doesn't retry a slow response.
     */
    public function handle(Request $request): Response
    {
        ProcessWhatsAppWebhook::dispatch($request->json()->all());

        return response('', 200);
    }
}
