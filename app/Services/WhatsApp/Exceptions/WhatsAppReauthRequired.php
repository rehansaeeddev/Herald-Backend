<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * The connection's access token is invalid or expired (Meta code 190 or 0),
 * whatever the HTTP status. Item 17's refresh/reconnect flow catches this.
 */
class WhatsAppReauthRequired extends WhatsAppApiException {}
