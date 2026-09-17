<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * The phone number is already connected to a different shop. Surfaced as a 409
 * rather than letting the unique index raise a database error.
 */
class WhatsAppNumberTaken extends WhatsAppApiException {}
