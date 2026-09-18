<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;

/**
 * Deleting a template that this shop's automations or campaigns still send would
 * break those live sends (they reference the template by name, and nothing
 * cascades). Thrown when the caller hasn't confirmed. Surfaced as
 * 409 {code:"template_in_use", used_by:{automations:[...], campaigns:[...]}}.
 * On confirm the references are detached (see TemplateManager::detachReferences).
 */
class TemplateInUse extends RuntimeException
{
    /**
     * @param  array{automations: list<string>, campaigns: list<string>}  $usage  names, for the warning
     */
    public function __construct(public readonly array $usage)
    {
        parent::__construct('This template is used by automations or campaigns.');
    }
}
