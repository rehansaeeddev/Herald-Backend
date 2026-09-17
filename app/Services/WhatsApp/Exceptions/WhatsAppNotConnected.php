<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * The shop has no usable WhatsApp connection — not connected, or missing its
 * access token or phone_number_id. Thrown before any HTTP call is made.
 */
class WhatsAppNotConnected extends WhatsAppApiException {}
