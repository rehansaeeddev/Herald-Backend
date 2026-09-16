<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves the HTML shell Shopify admin loads inside its iframe.
 * Stateless: it carries no shop data, the page fetches that from /api/herald/*.
 */
class EmbeddedAppController extends Controller
{
    public function __invoke(): Response
    {
        return response()->view('embedded', [
            'apiKey' => (string) config('shopify.api_key'),
        ]);
    }
}
