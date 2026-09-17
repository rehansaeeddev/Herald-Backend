<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;
use Throwable;

/** The phone number couldn't be parsed or isn't valid. 422 {code:"invalid_phone"}. */
class InvalidPhoneNumber extends RuntimeException
{
    /** @param  ?string  $value  the number as typed, for the :value message placeholder */
    public function __construct(string $message, public readonly ?string $value = null, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
