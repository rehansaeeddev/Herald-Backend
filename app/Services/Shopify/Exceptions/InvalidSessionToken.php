<?php

namespace App\Services\Shopify\Exceptions;

use RuntimeException;

/** The session token is missing, forged, expired or for another app/shop. */
class InvalidSessionToken extends RuntimeException {}
