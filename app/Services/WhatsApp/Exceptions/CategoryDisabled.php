<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * The shop has disabled this template category (allow_marketing / allow_utility
 * is false on the connection). Surfaced as 403 {code:"category_disabled"}.
 */
class CategoryDisabled extends WhatsAppApiException {}
