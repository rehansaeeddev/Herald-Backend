<?php

namespace Tests\Unit\WhatsApp;

use App\Enums\TemplateStatus;
use PHPUnit\Framework\TestCase;

class TemplateStatusTest extends TestCase
{
    public function test_maps_meta_statuses(): void
    {
        $this->assertSame(TemplateStatus::Approved, TemplateStatus::fromMeta('APPROVED'));
        $this->assertSame(TemplateStatus::InReview, TemplateStatus::fromMeta('PENDING'));
        $this->assertSame(TemplateStatus::InReview, TemplateStatus::fromMeta('IN_APPEAL'));
        $this->assertSame(TemplateStatus::Rejected, TemplateStatus::fromMeta('REJECTED'));
        $this->assertSame(TemplateStatus::Paused, TemplateStatus::fromMeta('PAUSED'));
        $this->assertSame(TemplateStatus::Disabled, TemplateStatus::fromMeta('DISABLED'));
    }

    public function test_pending_deletion_maps_to_disabled_not_in_review(): void
    {
        $this->assertSame(TemplateStatus::Disabled, TemplateStatus::fromMeta('PENDING_DELETION'));
    }

    public function test_unknown_status_falls_back_to_draft(): void
    {
        $this->assertSame(TemplateStatus::Draft, TemplateStatus::fromMeta('SOMETHING_NEW'));
    }

    public function test_only_approved_can_send(): void
    {
        $this->assertTrue(TemplateStatus::Approved->canSend());

        foreach ([TemplateStatus::Draft, TemplateStatus::InReview, TemplateStatus::Rejected, TemplateStatus::Paused, TemplateStatus::Disabled] as $status) {
            $this->assertFalse($status->canSend(), "{$status->value} must not be sendable");
        }
    }
}
