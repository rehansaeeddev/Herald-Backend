<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * A pasted token belongs to a different Meta app (its debug_token app_id is not
 * Herald's). Webhooks follow the app that owns the token, so such a token could
 * send but never receive — reject it.
 */
class WhatsAppForeignToken extends WhatsAppApiException {}
