<?php

namespace App\Services\Contacts\Exceptions;

use RuntimeException;

/** The CSV has no recognisable phone column. Surfaced as 422 {code:"no_phone_column"}. */
class NoPhoneColumn extends RuntimeException {}
