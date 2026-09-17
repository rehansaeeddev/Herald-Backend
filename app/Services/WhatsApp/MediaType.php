<?php

namespace App\Services\WhatsApp;

enum MediaType: string
{
    case Image = 'image';
    case Document = 'document';
    case Audio = 'audio';
    case Video = 'video';
    case Sticker = 'sticker';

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
