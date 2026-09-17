<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;

/**
 * Deleting a template on Meta removes it for every shop that shares the WABA
 * (Meta deletes by name across the whole account). This is thrown when another
 * connected shop still uses the template and the caller hasn't confirmed.
 * Surfaced as 409 {code:"template_shared", shops:[...]}.
 */
class TemplateShared extends RuntimeException
{
    /**
     * @param  array<int, string>  $shops  domains of the other shops using it
     */
    public function __construct(public readonly array $shops)
    {
        parent::__construct('This template is also used by another store on the same WhatsApp account.');
    }
}
