<?php

namespace App\Services\Shopify\Exceptions;

use RuntimeException;

/** The Admin API call failed (network, HTTP error or GraphQL errors). */
class ShopifyApiException extends RuntimeException {}
