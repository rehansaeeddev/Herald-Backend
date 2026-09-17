<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * A template reply referenced a template that isn't approved for this shop.
 * Surfaced as 422 {code:"template_not_approved"}.
 */
class TemplateNotApproved extends WhatsAppApiException {}
