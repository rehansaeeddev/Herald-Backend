<?php

namespace Tests\Unit\Ai;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappConnection;
use App\Services\Ai\AutoReplyPolicy;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AutoReplyPolicyTest extends TestCase
{
    private AutoReplyPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new AutoReplyPolicy;
    }

    private function connection(array $attrs = []): WhatsappConnection
    {
        return new WhatsappConnection(array_merge([
            'status' => 'connected', 'ai_mode' => 'auto', 'ai_kill' => false, 'ai_away' => false,
        ], $attrs));
    }

    // ---- isAway ------------------------------------------------------------

    public function test_manual_away_wins_over_everything(): void
    {
        $this->assertTrue($this->policy->isAway($this->connection(['ai_away' => true])));
    }

    public function test_no_schedule_is_not_away_unless_manual(): void
    {
        $this->assertFalse($this->policy->isAway($this->connection(['ai_business_hours' => null])));
    }

    public function test_within_business_hours_is_not_away_outside_is(): void
    {
        $now = Carbon::parse('2026-09-28 12:00', 'Asia/Karachi');
        $day = strtolower($now->format('D'));
        $c = $this->connection(['timezone' => 'Asia/Karachi', 'ai_business_hours' => [$day => ['open' => '09:00', 'close' => '17:00']]]);

        $this->assertFalse($this->policy->isAway($c, $now));                       // noon → open
        $this->assertTrue($this->policy->isAway($c, $now->copy()->setTime(20, 0))); // 8pm → away
        $this->assertTrue($this->policy->isAway($c, $now->copy()->setTime(7, 0)));  // 7am → away
    }

    public function test_a_day_not_in_the_schedule_is_away(): void
    {
        $now = Carbon::parse('2026-09-28 12:00', 'Asia/Karachi');
        $otherDay = strtolower($now->copy()->addDay()->format('D'));
        $c = $this->connection(['timezone' => 'Asia/Karachi', 'ai_business_hours' => [$otherDay => ['open' => '09:00', 'close' => '17:00']]]);

        $this->assertTrue($this->policy->isAway($c, $now)); // today is closed
    }

    public function test_business_hours_respect_the_connection_timezone(): void
    {
        // 09:00-17:00 Karachi (UTC+5) = 04:00-12:00 UTC.
        $day = strtolower(Carbon::parse('2026-09-28 12:00', 'Asia/Karachi')->format('D'));
        $c = $this->connection(['timezone' => 'Asia/Karachi', 'ai_business_hours' => [$day => ['open' => '09:00', 'close' => '17:00']]]);

        $this->assertFalse($this->policy->isAway($c, Carbon::parse('2026-09-28 06:00', 'UTC'))); // 11:00 Karachi → open
        $this->assertTrue($this->policy->isAway($c, Carbon::parse('2026-09-28 01:00', 'UTC')));  // 06:00 Karachi → away
    }

    // ---- shouldConsider ----------------------------------------------------

    private function conversation(array $attrs = []): Conversation
    {
        return new Conversation(array_merge(['ai_paused' => false], $attrs));
    }

    private function inbound(array $attrs = []): Message
    {
        return new Message(array_merge(['direction' => 'inbound', 'from_bot' => false, 'type' => 'text', 'body' => 'Where is my order?'], $attrs));
    }

    public function test_should_consider_a_clean_auto_away_text_message(): void
    {
        $this->assertTrue($this->policy->shouldConsider(
            $this->conversation(),
            $this->connection(['ai_away' => true]),
            $this->inbound(),
        ));
    }

    public function test_should_not_consider_when_disqualified(): void
    {
        $conv = $this->conversation();
        $away = $this->connection(['ai_away' => true]);

        // Not in auto mode.
        $this->assertFalse($this->policy->shouldConsider($conv, $this->connection(['ai_mode' => 'suggest', 'ai_away' => true]), $this->inbound()));
        // Kill switch.
        $this->assertFalse($this->policy->shouldConsider($conv, $this->connection(['ai_away' => true, 'ai_kill' => true]), $this->inbound()));
        // Not away.
        $this->assertFalse($this->policy->shouldConsider($conv, $this->connection(['ai_away' => false, 'ai_business_hours' => null]), $this->inbound()));
        // Disconnected.
        $this->assertFalse($this->policy->shouldConsider($conv, $this->connection(['ai_away' => true, 'status' => 'disconnected']), $this->inbound()));
        // Paused conversation.
        $this->assertFalse($this->policy->shouldConsider($this->conversation(['ai_paused' => true]), $away, $this->inbound()));
        // Already handed off.
        $this->assertFalse($this->policy->shouldConsider($this->conversation(['ai_handoff_at' => now()]), $away, $this->inbound()));
        // A bot's own message.
        $this->assertFalse($this->policy->shouldConsider($conv, $away, $this->inbound(['from_bot' => true])));
        // Non-text (media) — left for a human.
        $this->assertFalse($this->policy->shouldConsider($conv, $away, $this->inbound(['type' => 'image', 'body' => null])));
        // Empty text.
        $this->assertFalse($this->policy->shouldConsider($conv, $away, $this->inbound(['body' => '   '])));
    }
}
