<?php

namespace App\Services\WhatsApp;

enum MediaType: string
{
    case Image = 'image';
    case Document = 'document';
    case Audio = 'audio';
    case Video = 'video';
    case Sticker = 'sticker';

    /** Best-effort mapping from a MIME type to a WhatsApp media type. */
    public static function fromMime(string $mime): self
    {
        return match (true) {
            str_starts_with($mime, 'image/') => self::Image,
            str_starts_with($mime, 'video/') => self::Video,
            str_starts_with($mime, 'audio/') => self::Audio,
            default => self::Document,
        };
    }

    /** Captions are supported on image, video and document only. */
    public function supportsCaption(): bool
    {
        return in_array($this, [self::Image, self::Video, self::Document], true);
    }

    /** Only documents carry a filename. */
    public function supportsFilename(): bool
    {
        return $this === self::Document;
    }
}
