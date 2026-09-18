<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;

/**
 * Deleting a template needs the merchant's confirmation, and there can be more
 * than one reason at once — it's used by their automations/campaigns AND shared
 * with another store on the WABA. We collect EVERY reason and surface them
 * together (409 {code:"template_delete_confirm", warnings:[…]}), so a single
 * confirm=1 is honest: the merchant saw everything they're agreeing to, not just
 * the first reason that tripped.
 *
 * Each warning is a machine-readable array carrying its own code + details:
 *   - {code:"template_in_use", used_by:{automations:[names], campaigns:[names]}}
 *   - {code:"template_shared", shops:[domains]}
 */
class TemplateDeleteBlocked extends RuntimeException
{
    /**
     * @param  non-empty-list<array{code: string}>  $warnings
     */
    public function __construct(public readonly array $warnings)
    {
        parent::__construct('This template needs confirmation before it can be deleted.');
    }
}
