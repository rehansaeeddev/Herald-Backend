<?php

namespace App\Services\WhatsApp;

use App\Models\Shop;
use App\Models\WhatsappConnection;

/**
 * Caches inbound WhatsApp media on disk so the inbox doesn't re-download it from
 * Meta on every view. Media ids are immutable, so a cached file is always valid.
 * MediaStore owns the disk layout (shared with the GDPR redactor).
 */
class MediaProxy
{
    public function __construct(
        private readonly CloudApi $cloudApi,
        private readonly MediaStore $store,
    ) {}

    /**
     * Ensure the media is cached; return its disk path + MIME. Downloads from
     * Meta (sha256-verified) on a miss.
     *
     * @return array{path: string, mime: string}
     */
    public function cache(Shop $shop, WhatsappConnection $connection, string $mediaId): array
    {
        if ($this->store->has($shop->id, $mediaId)) {
            return $this->store->read($shop->id, $mediaId);
        }

        $media = $this->cloudApi->downloadMedia($connection, $mediaId);

        return $this->store->write($shop->id, $mediaId, $media->contents, $media->mimeType);
    }
}
