<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\MediaProxy;
use App\Services\WhatsApp\MediaStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams an inbound WhatsApp media file to the embedded app. The browser can't
 * hit Meta's auth-gated URL directly, so the inbox fetches this route with its
 * session token; we pull (and cache) the bytes and stream them back.
 */
class MediaController extends Controller
{
    public function __construct(
        private readonly MediaProxy $media,
        private readonly MediaStore $store,
    ) {}

    public function show(Request $request, string $mediaId): StreamedResponse
    {
        $shop = $this->shop($request);

        // Only serve media referenced by one of this shop's own messages.
        $message = $shop->messages()->where('media_id', $mediaId)->first();
        abort_unless($message !== null, 404);

        // Archived-and-since-pruned, or it never downloaded — don't re-fetch a
        // file we deliberately dropped; tell the inbox it's gone (item 53).
        abort_if($message->media_status === 'unavailable', 410, __('errors.media_unavailable'));

        $connection = $shop->loadMissing('whatsappConnection')->whatsappConnection;
        abort_if($connection === null || $connection->status !== 'connected', 409, 'WhatsApp is not connected.');

        try {
            ['path' => $path, 'mime' => $mime] = $this->media->cache($shop, $connection, $mediaId);
        } catch (WhatsAppApiException) {
            abort(502, 'Could not fetch the media.');
        }

        return $this->store->disk()->response($path, null, [
            'Content-Type' => $mime,
            // Media ids are immutable; let the browser cache within the session.
            'Cache-Control' => 'private, max-age=3600',
        ], 'inline');
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
