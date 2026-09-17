<?php

namespace App\Services\Commerce;

use App\Models\Campaign;
use App\Models\Checkout;
use App\Models\Contact;
use App\Models\Message;
use App\Models\ScheduledSend;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Exceptions\CategoryDisabled;
use App\Services\WhatsApp\Exceptions\NotOptedIn;
use App\Services\WhatsApp\Exceptions\TemplateNotApproved;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use App\Services\WhatsApp\Inbox;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The scheduled-send queue worker (item 34) — replaces the Node poller.
 *
 * Claims due scheduled_sends rows safely (row lock + claimed_at), re-checks the
 * world right before sending (expiry, cart still open, consent, connection, quiet
 * hours), then sends through the Inbox so consent, recording and reauth handling
 * are identical to a manual reply. It ONLY sends what's already queued; enqueue
 * lives in RecoveryScheduler (item 29) / AutomationScheduler (item 31) / campaigns.
 *
 * Every non-send outcome writes a stable code to last_error (the UI turns it into
 * a message later). Logs carry ids only — never a name or phone.
 */
class SendQueue
{
    /** Rows claimed per batch. */
    private const BATCH = 25;

    /** Overall time budget for one drain, so a minute's run can't overrun the next. */
    private const DRAIN_SECONDS = 50;

    /** A claim older than this is treated as abandoned (crashed worker) and re-taken. */
    private const STALE_CLAIM_MINUTES = 15;

    public function __construct(private readonly Inbox $inbox) {}

    /**
     * Drain due rows in batches until nothing's due or the time budget runs out.
     *
     * @return array<string, int> processed/sent/failed/cancelled/postponed counts
     */
    public function drain(): array
    {
        $startedAt = microtime(true);
        $totals = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'cancelled' => 0, 'postponed' => 0];

        do {
            $rows = $this->claim(self::BATCH);

            foreach ($rows as $row) {
                $outcome = $this->process($row);
                $totals['processed']++;
                $totals[$outcome]++;
            }

            $timeLeft = (microtime(true) - $startedAt) < self::DRAIN_SECONDS;
        } while ($rows->isNotEmpty() && $timeLeft);

        return $totals;
    }

    /**
     * Claim up to $limit due rows: lock them, stamp claimed_at. The lock plus the
     * "claimed_at null or stale" guard means two workers never take the same row;
     * a stale claim (crashed mid-send) is re-taken after STALE_CLAIM_MINUTES.
     *
     * @return Collection<int, ScheduledSend>
     */
    private function claim(int $limit): Collection
    {
        return DB::transaction(function () use ($limit) {
            $rows = ScheduledSend::query()
                ->with('shop.whatsappConnection')
                ->where('status', 'pending')
                ->where('run_at', '<=', now())
                ->where(function ($query) {
                    $query->whereNull('claimed_at')
                        ->orWhere('claimed_at', '<', now()->subMinutes(self::STALE_CLAIM_MINUTES));
                })
                ->orderBy('run_at')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            foreach ($rows as $row) {
                $row->forceFill(['claimed_at' => now()])->save();
            }

            return $rows;
        });
    }

    /** Run one claimed row: campaign lifecycle hooks (item 33b) around the pipeline. */
    private function process(ScheduledSend $row): string
    {
        $campaign = $this->campaignFor($row);

        if ($campaign !== null) {
            // A row whose campaign was cancelled must never go out.
            if ($campaign->status === 'cancelled') {
                return $this->cancel($row, 'campaign_cancelled');
            }
            // Working the first row of a scheduled campaign flips it to sending.
            if ($campaign->status === 'scheduled') {
                $campaign->forceFill(['status' => 'sending'])->save();
            }
        }

        $outcome = $this->pipeline($row);

        // A terminal outcome may have drained the campaign's last pending row.
        if ($campaign !== null && in_array($outcome, ['sent', 'failed', 'cancelled'], true)) {
            $this->completeCampaignIfDrained($row->shop, $campaign);
        }

        return $outcome;
    }

    /** The send pipeline for one claimed row. Returns the outcome bucket. */
    private function pipeline(ScheduledSend $row): string
    {
        $shop = $row->shop;
        $connection = $shop->whatsappConnection;

        // 1. Past its shelf life — never send days late.
        if ($row->expires_at !== null && now()->greaterThan($row->expires_at)) {
            return $this->cancel($row, 'expired');
        }

        // 2. Recovery send: the cart must still be open (order already recovered → drop).
        $checkout = null;
        if ($row->isCartRecovery()) {
            $checkout = $this->recoveryCheckout($shop, $row);
            if ($checkout === null || $checkout->status !== 'open') {
                return $this->cancel($row, 'cart_recovered');
            }
        }

        // 3. Consent: a marketing send needs a still-subscribed contact.
        if ($row->is_marketing) {
            $contact = $this->resolveContact($shop, $row);
            if ($contact === null || $contact->consent_status !== 'subscribed') {
                return $this->cancel($row, 'consent_withdrawn');
            }
        }

        // 4. Connection must be live — otherwise postpone (it may reconnect / reauth).
        if ($connection === null || $connection->status !== 'connected'
            || blank($connection->access_token) || blank($connection->phone_number_id)) {
            return $this->postpone($row, $connection?->status === 'reauth_required' ? 'reauth_required' : 'not_connected');
        }

        // 5. Quiet hours: postpone to the window's end, never drop.
        $resumeAt = $this->quietHoursResume($shop, $connection);
        if ($resumeAt !== null) {
            return $this->postpone($row, 'quiet_hours', $resumeAt);
        }

        // 6. Send.
        return $this->send($shop, $row, $checkout);
    }

    private function send(Shop $shop, ScheduledSend $row, ?Checkout $checkout): string
    {
        try {
            $conversation = $this->inbox->start($shop, [
                'wa_id' => '+'.$row->wa_id, // already E.164 digits — force international parse
                'name' => $row->contact_name,
                'phone' => $row->phone,
            ]);

            $message = $this->inbox->reply($shop, $conversation, [
                'type' => 'template',
                'template' => (string) $row->template_name,
                'language' => (string) $row->language,
                'components' => $this->components($row),
                // Per-attempt idempotency: a stale reclaim of the same attempt hits
                // this key instead of sending again.
                'client_message_id' => "ss:{$row->id}:{$row->attempts}",
            ]);
        } catch (NotOptedIn|CategoryDisabled) {
            return $this->cancel($row, 'consent_withdrawn');
        } catch (TemplateNotApproved) {
            return $this->cancel($row, 'template_not_approved');
        } catch (WhatsAppNotConnected) {
            return $this->postpone($row, 'not_connected');
        } catch (WhatsAppReauthRequired) {
            return $this->postpone($row, 'reauth_required');
        } catch (WhatsAppApiException $e) {
            // A timeout is wrapped with the ConnectionException as its cause: the
            // message may already have gone out, so NEVER retry — fail for review.
            if ($e->getPrevious() instanceof ConnectionException) {
                return $this->fail($row, 'ambiguous_timeout');
            }

            // Retry only rate limits + transient errors; a permanent Meta error
            // (bad number, template mismatch, …) would fail every attempt, so
            // fail at once and record its code.
            return $this->isRetryable($e)
                ? $this->retryOrFail($row, 'send_failed', $e->metaCode)
                : $this->fail($row, 'send_failed', $e->metaCode);
        }

        // Inbox returned without sending: a prior attempt with this id already exists.
        if ($message->status === 'sending') {
            // It was recorded but never confirmed (crash mid-send) → unknown outcome.
            return $this->fail($row, 'ambiguous_timeout');
        }
        if ($message->status !== 'sent' || blank($message->wa_message_id)) {
            // A prior attempt is definitively 'failed' → safe to try again.
            return $this->retryOrFail($row, 'send_failed');
        }

        return $this->markSent($row, $message, $checkout);
    }

    private function markSent(ScheduledSend $row, Message $message, ?Checkout $checkout): string
    {
        $row->forceFill([
            'status' => 'sent',
            'message_id' => $message->id,
            'attempts' => $row->attempts + 1,
            'last_error' => null,
        ])->save();

        // Recovery send: mark the cart contacted so it isn't nudged again.
        if ($checkout !== null) {
            $checkout->forceFill(['contacted_at' => now()])->save();
        }

        // Automation performance counters (campaigns count from linked messages).
        if ($row->kind === 'automation_send' && $row->automation_id !== null) {
            $row->shop->automations()
                ->whereKey($row->automation_id)
                ->increment('sends_count', 1, ['last_sent_at' => now()]);
        }

        return 'sent';
    }

    /** Cancel a contact's pending MARKETING sends — called on opt-out (item 25). */
    public function cancelPendingMarketing(Shop $shop, Contact $contact): int
    {
        return $shop->scheduledSends()
            ->where('status', 'pending')
            ->where('is_marketing', true)
            ->where(function ($query) use ($contact) {
                $query->where('contact_id', $contact->id)
                    ->orWhere('wa_id', $contact->wa_id);
            })
            ->update(['status' => 'cancelled', 'last_error' => 'consent_withdrawn']);
    }

    // ---- outcomes ---------------------------------------------------------

    private function cancel(ScheduledSend $row, string $code): string
    {
        $row->forceFill(['status' => 'cancelled', 'last_error' => $code])->save();

        return 'cancelled';
    }

    /** Push a send that can't go out yet; release the claim, don't spend an attempt. */
    private function postpone(ScheduledSend $row, string $code, ?Carbon $resumeAt = null): string
    {
        $row->forceFill([
            'run_at' => $resumeAt ?? now()->addMinutes((int) config('whatsapp.send_postpone_minutes', 15)),
            'claimed_at' => null,
            'last_error' => $code,
        ])->save();

        return 'postponed';
    }

    private function fail(ScheduledSend $row, string $code, ?int $metaCode = null): string
    {
        $row->forceFill([
            'status' => 'failed',
            'attempts' => $row->attempts + 1,
            'last_error' => $code,
            'error_code' => $metaCode !== null ? (string) $metaCode : $row->error_code,
        ])->save();

        return 'failed';
    }

    /** Reschedule with backoff, or fail once the backoff schedule is exhausted. */
    private function retryOrFail(ScheduledSend $row, string $code, ?int $metaCode = null): string
    {
        $attempts = $row->attempts + 1;
        $backoff = (array) config('whatsapp.send_backoff_minutes', [5, 15, 45]);

        if ($attempts > count($backoff)) {
            return $this->fail($row, $code, $metaCode);
        }

        $row->forceFill([
            'attempts' => $attempts,
            'claimed_at' => null,
            'run_at' => now()->addMinutes((int) $backoff[$attempts - 1]),
            'last_error' => $code,
            'error_code' => $metaCode !== null ? (string) $metaCode : $row->error_code,
        ])->save();

        return 'postponed';
    }

    /** Retry only rate limits + transient errors; permanent Meta errors fail at once. */
    private function isRetryable(WhatsAppApiException $e): bool
    {
        // Rate limits (4, 80007, 130429, 131048, 131056) + temporary errors (1, 2, 131000).
        $retryable = [4, 80007, 130429, 131048, 131056, 1, 2, 131000];

        return in_array($e->metaCode, $retryable, true) || ($e->httpStatus ?? 0) >= 500;
    }

    /** The campaign a campaign_send row belongs to (shop-scoped), or null. */
    private function campaignFor(ScheduledSend $row): ?Campaign
    {
        if ($row->kind !== 'campaign_send' || $row->campaign_id === null) {
            return null;
        }

        return $row->shop->campaigns()->find($row->campaign_id);
    }

    /** Mark a campaign sent once it has no pending rows left (item 33b). */
    private function completeCampaignIfDrained(Shop $shop, Campaign $campaign): void
    {
        if (in_array($campaign->status, ['sent', 'cancelled'], true)) {
            return;
        }

        $stillPending = $shop->scheduledSends()
            ->where('campaign_id', $campaign->id)
            ->where('status', 'pending')
            ->exists();

        if (! $stillPending) {
            $campaign->forceFill(['status' => 'sent', 'sent_at' => $campaign->sent_at ?? now()])->save();
        }
    }

    // ---- checks -----------------------------------------------------------

    private function recoveryCheckout(Shop $shop, ScheduledSend $row): ?Checkout
    {
        $checkoutId = $row->recoveryCheckoutId();

        return $checkoutId === null
            ? null
            : $shop->checkouts()->where('checkout_id', $checkoutId)->first();
    }

    private function resolveContact(Shop $shop, ScheduledSend $row): ?Contact
    {
        if ($row->contact_id !== null) {
            return $shop->contacts()->whereKey($row->contact_id)->first();
        }

        return $row->wa_id === null
            ? null
            : $shop->contacts()->where('wa_id', $row->wa_id)->first();
    }

    /**
     * If now falls inside the connection's quiet hours, the instant they end.
     * Window is "HH:MM-HH:MM" in the connection's timezone (→ shop → UTC); an
     * end before the start means it wraps past midnight.
     */
    private function quietHoursResume(Shop $shop, WhatsappConnection $connection): ?Carbon
    {
        $window = trim((string) $connection->quiet_hours);
        if (! str_contains($window, '-')) {
            return null;
        }

        $tz = $connection->timezone ?: ($shop->timezone ?: 'UTC');
        [$start, $end] = array_map('trim', explode('-', $window, 2));

        try {
            $now = now()->timezone($tz);
            $startAt = $now->copy()->setTimeFromTimeString($start);
            $endAt = $now->copy()->setTimeFromTimeString($end);
        } catch (\Throwable) {
            return null; // malformed window → treat as no quiet hours
        }

        if ($startAt->lessThanOrEqualTo($endAt)) {
            // Same-day window, e.g. 01:00-06:00.
            return $now->betweenIncluded($startAt, $endAt) ? $endAt : null;
        }

        // Overnight window, e.g. 22:00-08:00.
        if ($now->greaterThanOrEqualTo($startAt)) {
            return $endAt->addDay();  // evening → resume tomorrow morning
        }
        if ($now->lessThanOrEqualTo($endAt)) {
            return $endAt;            // early morning → resume this morning
        }

        return null;
    }

    /**
     * Positional variables → a Meta body component. Automations/recovery only ever
     * carry body values (or none); headers/buttons aren't used here.
     *
     * @return array<int, array<string, mixed>>
     */
    private function components(ScheduledSend $row): array
    {
        $vars = is_array($row->variables) ? array_values($row->variables) : [];
        if ($vars === []) {
            return [];
        }

        return [[
            'type' => 'body',
            'parameters' => array_map(fn ($value): array => ['type' => 'text', 'text' => (string) $value], $vars),
        ]];
    }
}
