<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * A free-form reply was attempted outside the 24-hour customer-service window
 * (either our pre-check, or Meta's 131047). Surfaced as 422 {code:"window_closed"}
 * so the UI can offer a template picker.
 */
class WindowClosed extends WhatsAppApiException {}
