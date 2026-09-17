<?php

namespace App\Services\WhatsApp;

use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Support\Facades\Storage;

/**
 * Caches inbound WhatsApp media on disk so the inbox doesn't re-download it from
 * Meta on every view. Media ids are immutable, so a cached file is always valid.
 */
class MediaProxy
{
    public function __construct(private readonly CloudApi $cloudApi) {}

    /**
     * Ensure the media is cached; return its disk path + MIME. Downloads from
     * Meta (sha256-verified) on a miss.
     *
     * @return array{path: string, mime: string}
     */
    public function cache(Shop $shop, WhatsappConnection $connection, string $mediaId): array
    {
        $base = 'whatsapp-media/'.hash('sha256', $shop->id.':'.$mediaId);
        $disk = Storage::disk('local');

        if ($disk->exists($base) && $disk->exists($base.'.mime')) {
            return ['path' => $base, 'mime' => (string) $disk->get($base.'.mime')];
        }

        $media = $this->cloudApi->downloadMedia($connection, $mediaId);
        $disk->put($base, $media->contents);
        $disk->put($base.'.mime', $media->mimeType);

        return ['path' => $base, 'mime' => $media->mimeType];
    }
}
