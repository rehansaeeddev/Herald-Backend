<?php

namespace App\Services\Ai;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappConnection;
use Illuminate\Support\Carbon;

/**
 * The cheap, synchronous decision of whether an inbound message should even be
 * CONSIDERED for an auto-reply (docs/designs/ai-assistant.md §3/§11). Run in the
 * webhook to decide whether to enqueue the job; the job re-checks these plus the
 * query-based ones (caps, human-active, debounce) before it sends.
 *
 * Pure logic, no I/O — quiet hours and opt-out are deliberately NOT here (§4a: a
 * customer-triggered service reply is exempt from those).
 */
class AutoReplyPolicy
{
    /**
     * Is the shop "away"? Manual Away wins; otherwise it's away outside the
     * business-hours window for today (in the connection's timezone). With no
     * schedule set, only manual Away counts — we never invent a 24/7 bot.
     */
    public function isAway(WhatsappConnection $connection, ?Carbon $now = null): bool
    {
        if ($connection->ai_away) {
            return true;
        }

        $hours = $connection->ai_business_hours;
        if (empty($hours) || ! is_array($hours)) {
            return false;
        }

        $tz = $connection->timezone ?: (string) config('app.timezone', 'UTC');
        $now = ($now ? $now->copy() : Carbon::now())->setTimezone($tz);

        $today = $hours[strtolower($now->format('D'))] ?? null; // 'mon'..'sun'
        if (! is_array($today) || ! isset($today['open'], $today['close'])) {
            return true; // closed today → away
        }

        $open = $this->minutes((string) $today['open']);
        $close = $this->minutes((string) $today['close']);
        $current = ((int) $now->format('G')) * 60 + (int) $now->format('i');

        // Normal window vs one crossing midnight (close <= open).
        $isOpen = $close > $open
            ? ($current >= $open && $current < $close)
            : ($current >= $open || $current < $close);

        return ! $isOpen;
    }

    /**
     * The cheap guards that don't need a query. True → enqueue the auto-reply job.
     * (The job adds: caps, no-recent-human-reply, and the debounce/latest check.)
     */
    public function shouldConsider(Conversation $conversation, WhatsappConnection $connection, Message $inbound, ?Carbon $now = null): bool
    {
        if ($connection->status !== 'connected') {
            return false;
        }
        if ($connection->ai_mode !== 'auto' || $connection->ai_kill) {
            return false;
        }
        if (! $this->isAway($connection, $now)) {
            return false;
        }
        if ($conversation->ai_paused || $conversation->ai_handoff_at !== null) {
            return false; // silenced here, or already with a human
        }
        if ($inbound->direction !== 'inbound' || $inbound->from_bot) {
            return false;
        }
        // Only a real text message triggers an attempt — media/location/etc. the
        // bot can't ground an answer in, so they're left for a human.
        if ($inbound->type !== 'text' || trim((string) $inbound->body) === '') {
            return false;
        }

        return true;
    }

    /** "HH:MM" → minutes since midnight (invalid → 0). */
    private function minutes(string $time): int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m)) {
            return 0;
        }

        return ((int) $m[1]) * 60 + (int) $m[2];
    }
}
