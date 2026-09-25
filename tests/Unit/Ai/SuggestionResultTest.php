<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\SuggestionResult;
use Tests\TestCase;

class SuggestionResultTest extends TestCase
{
    public function test_it_parses_a_well_formed_response(): void
    {
        $result = SuggestionResult::fromModelJson(
            json_encode(['reply' => '  Your order ships tomorrow.  ', 'confidence' => 0.82, 'handoff' => false, 'reason' => 'Order status is known.'])
        );

        $this->assertSame('Your order ships tomorrow.', $result->reply); // trimmed
        $this->assertSame(0.82, $result->confidence);
        $this->assertFalse($result->handoff);
        // A normal reply carries no reason code; free text is dropped, never stored.
        $this->assertNull($result->reason);
    }

    public function test_invalid_json_becomes_a_handoff(): void
    {
        $result = SuggestionResult::fromModelJson('not json at all');

        $this->assertSame('', $result->reply);
        $this->assertSame(0.0, $result->confidence);
        $this->assertTrue($result->handoff);
        $this->assertSame('provider_error', $result->reason);
    }

    public function test_json_that_is_not_an_object_becomes_a_handoff(): void
    {
        // Valid JSON, but a scalar / list — nothing to read fields from.
        $this->assertTrue(SuggestionResult::fromModelJson('42')->handoff);
        $this->assertTrue(SuggestionResult::fromModelJson('"just a string"')->handoff);
    }

    public function test_confidence_is_clamped_to_0_1(): void
    {
        $this->assertSame(1.0, SuggestionResult::fromModelJson('{"confidence": 1.5}')->confidence);
        $this->assertSame(0.0, SuggestionResult::fromModelJson('{"confidence": -0.3}')->confidence);
        // A stringy number still parses (some models quote it).
        $this->assertSame(0.8, SuggestionResult::fromModelJson('{"confidence": "0.8"}')->confidence);
    }

    public function test_missing_fields_fall_back_to_safe_defaults(): void
    {
        $result = SuggestionResult::fromModelJson('{}');

        $this->assertSame('', $result->reply);
        $this->assertSame(0.0, $result->confidence);
        $this->assertFalse($result->handoff);
        $this->assertNull($result->reason);
    }

    public function test_blank_reason_is_normalised_to_null(): void
    {
        $this->assertNull(SuggestionResult::fromModelJson('{"reason": "   "}')->reason);
        $this->assertNull(SuggestionResult::fromModelJson('{"reply": "hi"}')->reason);
    }

    public function test_handoff_coerces_stringy_and_numeric_booleans(): void
    {
        $this->assertTrue(SuggestionResult::fromModelJson('{"handoff": true}')->handoff);
        $this->assertTrue(SuggestionResult::fromModelJson('{"handoff": "true"}')->handoff);
        $this->assertTrue(SuggestionResult::fromModelJson('{"handoff": 1}')->handoff);
        // The trap: a real model sometimes returns the STRING "false".
        $this->assertFalse(SuggestionResult::fromModelJson('{"handoff": "false"}')->handoff);
        $this->assertFalse(SuggestionResult::fromModelJson('{"handoff": 0}')->handoff);
    }

    public function test_handoff_factory_builds_a_no_draft_result(): void
    {
        $result = SuggestionResult::handoff('provider_error');

        $this->assertSame('', $result->reply);
        $this->assertSame(0.0, $result->confidence);
        $this->assertTrue($result->handoff);
        $this->assertSame('provider_error', $result->reason);
    }

    public function test_reason_is_coerced_to_a_known_code_and_never_free_text(): void
    {
        // A valid code is kept.
        $this->assertSame('forbidden_topic', SuggestionResult::fromModelJson('{"handoff": true, "reason": "forbidden_topic"}')->reason);

        // Free text (which would carry the shopper's words) is DROPPED, not stored —
        // a handoff falls back to the safe default code instead.
        $leaky = SuggestionResult::fromModelJson('{"handoff": true, "reason": "customer demanded a 50% discount code"}');
        $this->assertSame('escalation', $leaky->reason);
        $this->assertStringNotContainsString('discount', (string) $leaky->reason);

        // An unknown code on a handoff → safe default.
        $this->assertSame('escalation', SuggestionResult::fromModelJson('{"handoff": true, "reason": "banana"}')->reason);

        // Anything unrecognised on a NON-handoff → null (no reason needed).
        $this->assertNull(SuggestionResult::fromModelJson('{"handoff": false, "reason": "whatever the model said"}')->reason);

        // The factory coerces too.
        $this->assertSame('escalation', SuggestionResult::handoff('not a real code')->reason);
    }
}
