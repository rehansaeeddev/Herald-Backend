<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;

/**
 * A local (non-international) number was given but the shop's country is
 * unknown, so it can't be parsed. Surfaced as 422 {code:"country_code_required"}.
 */
class CountryCodeRequired extends RuntimeException {}
