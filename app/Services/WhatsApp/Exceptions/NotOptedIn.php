<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * A business-initiated template was blocked because the contact has not opted
 * in as the shop's policy requires. Surfaced as 403 {code:"not_opted_in"}.
 */
class NotOptedIn extends WhatsAppApiException {}
