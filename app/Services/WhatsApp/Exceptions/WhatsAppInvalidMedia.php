<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * An uploaded media file failed validation (unsupported MIME type, or over
 * Meta's per-type size limit). Surfaced as 422 {code:"invalid_media"}.
 */
class WhatsAppInvalidMedia extends WhatsAppApiException {}
