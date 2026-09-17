<?php

namespace App\Jobs;

use App\Models\Campaign;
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
        $campaign = $this->campaign->loadMissing('shop');
        $shop = $campaign->shop;

        // Resolve the target segment explicitly (never lazy-load through the model).
        $segment = $campaign->segment_id !== null
            ? $shop->segments()->find($campaign->segment_id)
            : null;

        $runAt = $this->runAt;
        $expiresAt = $runAt->copy()->addHours((int) config('whatsapp.send_ttl_hours', 24));

        app(SegmentMembers::class)->query($shop, $segment)
            ->select(['id', 'wa_id', 'name', 'phone'])
            ->chunkById(self::CHUNK, function ($contacts) use ($shop, $campaign, $runAt, $expiresAt): void {
                foreach ($contacts as $contact) {
                    $shop->scheduledSends()->firstOrCreate(
                        ['dedupe_key' => "campaign:{$campaign->id}:{$contact->id}"],
                        [
                            'kind' => 'campaign_send',
                            'is_marketing' => true,
                            'campaign_id' => $campaign->id,
                            'contact_id' => $contact->id,
                            'wa_id' => $contact->wa_id,
                            'contact_name' => $contact->name,
                            'phone' => $contact->phone,
                            'template_name' => $campaign->template_name,
                            'language' => $this->language,
                            'variables' => [],
                            'run_at' => $runAt,
                            'expires_at' => $expiresAt,
                            'status' => 'pending',
                        ],
                    );
                }
            });
    }
}
