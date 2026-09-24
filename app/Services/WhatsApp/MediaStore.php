<?php

namespace App\Services\WhatsApp;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Owns where inbound WhatsApp media lives on disk and how it is addressed, so the
 * proxy that caches it and the GDPR redactor that erases it agree on one layout.
 *
 * Files are laid out per shop — whatsapp-media/{shop}/{sha256(mediaId)} — so a
 * shop's media can be swept in a single deleteDirectory() on shop/redact or
 * uninstall, while one customer's media is removed file-by-file on
 * customers/redact. A ".mime" sidecar beside each file records its content type.
 */
class MediaStore
{
    /**
     * The disk media is cached on. Local for dev; production should point this at
     * s3 — the app server's local disk doesn't survive a redeploy (item 53).
     */
    private const DISK = 'local';

    private const ROOT = 'whatsapp-media';

    public function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /** The directory holding every cached media file for one shop. */
    public function directory(int|string $shopId): string
    {
        return self::ROOT.'/'.$shopId;
    }

    /** The cached file path for one media id (the id is hashed, never exposed). */
    public function path(int|string $shopId, string $mediaId): string
    {
        return $this->directory($shopId).'/'.hash('sha256', $mediaId);
    }

    /** True once both the file and its mime sidecar are on disk. */
    public function has(int|string $shopId, string $mediaId): bool
    {
        $path = $this->path($shopId, $mediaId);

        return $this->disk()->exists($path) && $this->disk()->exists($path.'.mime');
    }

    /** @return array{path: string, mime: string} */
    public function read(int|string $shopId, string $mediaId): array
    {
        $path = $this->path($shopId, $mediaId);

        return ['path' => $path, 'mime' => (string) $this->disk()->get($path.'.mime')];
    }

    /** @return array{path: string, mime: string} */
    public function write(int|string $shopId, string $mediaId, string $contents, string $mime): array
    {
        $path = $this->path($shopId, $mediaId);
        $disk = $this->disk();
        $disk->put($path, $contents);
        $disk->put($path.'.mime', $mime);

        return ['path' => $path, 'mime' => $mime];
    }

    /** Erase one media file (and its sidecar) — used by customers/redact. */
    public function forget(int|string $shopId, string $mediaId): void
    {
        $path = $this->path($shopId, $mediaId);
        $this->disk()->delete([$path, $path.'.mime']);
    }

    /** Erase every cached media file for a shop — used by shop/redact + uninstall. */
    public function forgetShop(int|string $shopId): void
    {
        $this->disk()->deleteDirectory($this->directory($shopId));
    }
}
