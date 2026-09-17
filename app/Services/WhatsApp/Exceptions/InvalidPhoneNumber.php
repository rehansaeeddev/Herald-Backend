<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;

/** The phone number couldn't be parsed or isn't valid. 422 {code:"invalid_phone"}. */
class InvalidPhoneNumber extends RuntimeException {}
