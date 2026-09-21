<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\ScheduledSend;
use App\Services\Commerce\CampaignVariables;
use App\Services\Commerce\SegmentMembers;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Fans a campaign out into one scheduled_sends row per subscribed recipient
 * (item 33). Runs on the queue so a large segment doesn't block the request; the
 * actual sending is done later by the SendQueue worker (item 34) — this job only
 * writes rows and NEVER calls WhatsApp.
 *
 * Every row is enqueued with firstOrCreate on a per-recipient dedupe_key, so a
 * retried job (or a re-dispatch) never double-enqueues a recipient. run_at is the
 * caller's send time (now for send-now, the campaign's scheduled_at for a
 * scheduled send); the worker drains rows once run_at <= now.
 */
class EnqueueCampaignSends implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Recipients enqueued per chunk, so a big segment stays off the heap. */
    private const CHUNK = 500;

    public function __construct(
        public Campaign $campaign,
        public Carbon $runAt,
        public string $language,
    ) {}

    public function handle(): void
    {
        // Reload — the merchant may have cancelled between dispatch and now.
        $campaign = $this->campaign->fresh();
        if ($campaign === null || $campaign->status === 'cancelled') {
            return;
        }

        $shop = $campaign->loadMissing('shop')->shop;

        // Resolve the target segment explicitly (never lazy-load through the model).
        $segment = $campaign->segment_id !== null
            ? $shop->segments()->find($campaign->segment_id)
            : null;

        $runAt = $this->runAt->toDateTimeString();
        $expiresAt = $this->runAt->copy()->addHours((int) config('whatsapp.send_ttl_hours', 24))->toDateTimeString();

        // The template's body variables, in the order Meta expects (send_spec). We
        // resolve the campaign's mapping into each row's positional `variables` so
        // the send worker stays unchanged. No template row (or no vars) → [].
        $template = $shop->templates()
            ->where('name', $campaign->template_name)
            ->where('language', $this->language)
            ->first();
        $bodyVars = $template?->send_spec['body_vars'] ?? [];
        $variables = app(CampaignVariables::class);

        app(SegmentMembers::class)->query($shop, $segment)
            ->select(['id', 'wa_id', 'name', 'phone'])
            ->chunkById(self::CHUNK, function ($contacts) use ($shop, $campaign, $runAt, $expiresAt, $bodyVars, $variables): bool {
                // Stop mid-fan-out if the campaign was cancelled since we started.
                if (Campaign::whereKey($campaign->id)->value('status') === 'cancelled') {
                    return false;
                }

                $now = now()->toDateTimeString();
                $rows = [];
                foreach ($contacts as $contact) {
                    $rows[] = [
                        'shop_id' => $shop->id,
                        'kind' => 'campaign_send',
                        'is_marketing' => 1,
                        'campaign_id' => $campaign->id,
                        'contact_id' => $contact->id,
                        'wa_id' => $contact->wa_id,
                        'contact_name' => $contact->name,
                        'phone' => $contact->phone,
                        'template_name' => $campaign->template_name,
                        'language' => $this->language,
                        'variables' => json_encode($variables->resolve($shop, $campaign, $contact, $bodyVars)),
                        'run_at' => $runAt,
                        'expires_at' => $expiresAt,
                        'status' => 'pending',
                        'attempts' => 0,
                        'dedupe_key' => "campaign:{$campaign->id}:{$contact->id}",
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                // One insert per chunk; the (shop_id, dedupe_key) unique blocks
                // duplicates, so a retried job never double-enqueues.
                ScheduledSend::insertOrIgnore($rows);

                return true;
            });

        // Empty segment → no rows, so the worker's "no pending left → sent" never
        // fires and the campaign would hang in sending. Finish it here.
        $hasPending = $shop->scheduledSends()
            ->where('campaign_id', $campaign->id)
            ->where('status', 'pending')
            ->exists();

        if (! $hasPending && Campaign::whereKey($campaign->id)->value('status') !== 'cancelled') {
            Campaign::whereKey($campaign->id)->update(['status' => 'sent', 'sent_at' => now()]);
        }
    }
}
