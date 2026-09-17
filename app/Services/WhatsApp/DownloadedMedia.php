<?php

namespace App\Services\WhatsApp;

/** A media file fetched from the WhatsApp Cloud API, verified against its sha256. */
final readonly class DownloadedMedia
{
    public function __construct(
        public string $contents,
        public string $mimeType,
        public string $sha256,
        public int $sizeBytes,
    ) {}
}
