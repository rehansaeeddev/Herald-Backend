<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * The Meta app credentials (WHATSAPP_APP_ID / WHATSAPP_APP_SECRET) are missing.
 * This is a server misconfiguration, not a merchant error.
 */
class WhatsAppNotConfigured extends WhatsAppApiException {}
