<?php

namespace App\Services\Shopify\Exceptions;

use RuntimeException;

/**
 * We have no usable access token for the shop. The embedded app has to send a
 * fresh session token so the backend can run token exchange again. API
 * requests turn this into a 401 that App Bridge retries automatically.
 */
class ShopifyReauthRequired extends RuntimeException {}
