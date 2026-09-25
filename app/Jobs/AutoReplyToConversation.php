<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappConnection;
use App\Services\Ai\AutoReplyPolicy;
use App\Services\Ai\ReplySuggester;
use App\Services\WhatsApp\Inbox;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Answers a customer automatically while the shop is away (item 42 stage 2 —
 * docs/designs/ai-assistant.md §11). Dispatched from the inbound webhook only
 * when the cheap guards pass; this re-checks everything, then either sends a
 * grounded reply or hands the chat to a human. Never throws out — a failure
 * degrades to "a human will pick it up".
 *
 * Idempotent per inbound message via the client_message_id, so a retry can't
 * double-send.
 */
class AutoReplyToConversation implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public function __construct(public readonly int $conversationId, public readonly int $inboundMessageId) {}

    public function handle(AutoReplyPolicy $policy, ReplySuggester $suggester, Inbox $inbox): void
    {
        $conversation = Conversation::with(['contact', 'shop.whatsappConnection'])->find($this->conversationId);
        $shop = $conversation?->shop;
        $connection = $shop?->whatsappConnection;
        $inbound = Message::find($this->inboundMessageId);

        if ($conversation === null || $shop === null || $connection === null || $inbound === null) {
            return;
        }

        // Cheap guards may have flipped since dispatch (paused, killed, handed off…).
        if (! $policy->shouldConsider($conversation, $connection, $inbound)) {
            return;
        }

        // Debounce: a newer inbound arrived — its own job handles the latest state.
        if ($this->hasNewerInbound($shop, $conversation, $inbound)) {
            return;
        }

        // Already acted on this inbound (a retry or a duplicate dispatch)? The
        // send path stamps 'ai:{id}'; the handoff path is blocked by shouldConsider
        // (ai_handoff_at set), so this keeps the whole job idempotent.
        if ($shop->messages()->where('client_message_id', 'ai:'.$inbound->id)->exists()) {
            return;
        }

        // A human replied recently — stay out of their way.
        if ($this->humanActive($shop, $conversation)) {
            return;
        }

        // Rate caps. 0/day means auto-reply is switched off.
        $dailyCap = (int) $connection->ai_daily_cap;
        if ($dailyCap <= 0) {
            return;
        }
        $sentToday = $shop->messages()->where('from_bot', true)->where('created_at', '>=', now()->startOfDay())->count();
        $sentHere = $shop->messages()->where('conversation_id', $conversation->id)->where('from_bot', true)->count();
        if ($sentToday >= $dailyCap || $sentHere >= (int) $connection->ai_per_conversation_cap) {
            // Over a cap → hand to a human rather than go silent.
            $this->handoff($conversation, $connection, $inbox, 'escalation');

            return;
        }

        $suggestion = $suggester->suggest($conversation, $this->threshold($connection->ai_confidence));

        if (! $suggestion->canAutoSend()) {
            $this->handoff($conversation, $connection, $inbox, $suggestion->reason ?? 'escalation');

            return;
        }

        // The first automated reply in a conversation carries the disclosure (§7).
        $firstBotReply = ! $shop->messages()->where('conversation_id', $conversation->id)->where('from_bot', true)->exists();
        $text = $firstBotReply ? $this->greeting($connection)."\n\n".$suggestion->reply : $suggestion->reply;

        try {
            $inbox->reply($shop, $conversation, [
                'type' => 'text',
                'body' => $text,
                'from_bot' => true,
                'client_message_id' => 'ai:'.$inbound->id,
            ]);
        } catch (Throwable) {
            // Window/consent/API failure — leave it for a human, never crash.
            return;
        }

        // Keep it unread so the merchant can review what the bot said (§9), and
        // stamp the reply time for the per-conversation cap + debounce.
        $conversation->forceFill(['last_bot_reply_at' => now(), 'unread' => true])->save();

        $shop->activityEvents()->create([
            'category' => 'reply',
            'tone' => 'info',
            'text' => 'AI answered a customer automatically.',
            'meta' => ['type' => 'ai_auto_reply', 'conversation_id' => $conversation->id, 'confidence' => $suggestion->confidence],
        ]);
    }

    private function handoff(Conversation $conversation, WhatsappConnection $connection, Inbox $inbox, ?string $reason): void
    {
        // One holding message per handoff cycle. shouldConsider() blocks re-entry
        // while ai_handoff_at is set, so this can't repeat until a human clears it.
        // Sent BEFORE the flags so record()'s unread=false doesn't undo ours.
        if ($connection->ai_holding_enabled) {
            $this->sendHolding($conversation, $connection, $inbox);
        }

        $conversation->forceFill(['ai_handoff_at' => now(), 'unread' => true])->save();

        $conversation->shop?->activityEvents()->create([
            'category' => 'system',
            'tone' => 'warning',
            'text' => 'AI handed a conversation to your team.',
            'meta' => ['type' => 'ai_handoff', 'conversation_id' => $conversation->id, 'reason' => $reason ?? 'escalation'],
        ]);
    }

    private function sendHolding(Conversation $conversation, WhatsappConnection $connection, Inbox $inbox): void
    {
        $shop = $conversation->shop;
        if ($shop === null) {
            return;
        }

        $text = trim((string) $connection->ai_holding_message)
            ?: 'Thanks for your message! Our team isn’t available right now — we’ll reply as soon as we’re back.';

        try {
            // from_bot omitted (false): a canned acknowledgement, not an AI reply,
            // so it never counts toward the rate caps (§6). Idempotent per inbound.
            $inbox->reply($shop, $conversation, [
                'type' => 'text',
                'body' => $text,
                'client_message_id' => 'ai-hold:'.$this->inboundMessageId,
            ]);
        } catch (Throwable) {
            // Best-effort — a failed holding message never blocks the handoff.
        }
    }

    private function hasNewerInbound($shop, Conversation $conversation, Message $inbound): bool
    {
        return $shop->messages()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->where('id', '>', $inbound->id)
            ->exists();
    }

    private function humanActive($shop, Conversation $conversation): bool
    {
        $minutes = (int) config('ai.auto.human_active_minutes', 10);

        return $shop->messages()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('from_bot', false)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->exists();
    }

    private function greeting(WhatsappConnection $connection): string
    {
        return trim((string) $connection->ai_greeting)
            ?: 'You’re chatting with our automated assistant — a team member will step in when needed.';
    }

    private function threshold(?string $level): float
    {
        $map = (array) config('ai.auto.confidence_thresholds', []);

        return (float) ($map[$level] ?? $map['balanced'] ?? 0.6);
    }
}
