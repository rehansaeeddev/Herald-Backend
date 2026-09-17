<?php

namespace App\Enums;

/**
 * Review status of a WhatsApp message template.
 *
 * Meta reports status in UPPER_SNAKE across several shapes (the list API's
 * `status`, the `message_template_status_update` webhook's `event`). fromMeta()
 * folds all of them onto our vocabulary. Only Approved templates may be sent —
 * sending anything else triggers Meta error 132001 (template does not exist /
 * not approved), so we gate on it before the API call.
 */
enum TemplateStatus: string
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Paused = 'paused';
    case Disabled = 'disabled';

    /** Map any Meta status/event string onto our vocabulary. */
    public static function fromMeta(string $status): self
    {
        return match (strtoupper(trim($status))) {
            'APPROVED' => self::Approved,
            'PENDING', 'IN_APPEAL' => self::InReview,
            'REJECTED' => self::Rejected,
            'PAUSED', 'FLAGGED', 'LIMIT_EXCEEDED' => self::Paused,
            // PENDING_DELETION and DELETED are terminal — treat as disabled, not
            // "in review": the template is on its way out, never sendable again.
            'DISABLED', 'PENDING_DELETION', 'DELETED' => self::Disabled,
            default => self::Draft,
        };
    }

    /** Only approved templates deliver; everything else is rejected by Meta. */
    public function canSend(): bool
    {
        return $this === self::Approved;
    }

    /** A locally-authored template not yet submitted to Meta. */
    public function isDraft(): bool
    {
        return $this === self::Draft;
    }
}
