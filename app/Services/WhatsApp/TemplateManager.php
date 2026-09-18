<?php

namespace App\Services\WhatsApp;

use App\Enums\TemplateStatus;
use App\Models\Automation;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Concerns\InteractsWithGraphApi;
use App\Services\WhatsApp\Exceptions\NotATestNumber;
use App\Services\WhatsApp\Exceptions\TemplateDeleteBlocked;
use App\Services\WhatsApp\Exceptions\TemplateNotApproved;
use App\Services\WhatsApp\Exceptions\TemplateParamsIncomplete;
use App\Services\WhatsApp\Exceptions\TestSendThrottled;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Support\PhoneMask;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Reads WhatsApp message templates from Meta and mirrors them into our
 * `templates` table (item 22a). Writes (create/edit/delete/test-send) live in
 * item 22b.
 *
 * Templates belong to a WhatsApp Business Account (WABA), not a phone number, so
 * a WABA shared by several stores has ONE template set. sync() therefore fetches
 * once for the WABA and writes the result into every connected shop that shares
 * it. Local drafts (status=draft, no meta id) are never touched by a sync.
 */
class TemplateManager
{
    use InteractsWithGraphApi;

    /** Test-send rate limit per shop. */
    private const TEST_SEND_MAX_PER_MINUTE = 10;

    private const TEST_SEND_DECAY_SECONDS = 60;

    public function __construct(
        private readonly CloudApi $cloudApi,
        private readonly PhoneNumber $phoneNumber,
        private readonly TemplateUsage $usage,
    ) {}

    /**
     * Pull the WABA's templates from Meta and upsert them into every shop that
     * shares the account.
     *
     * @return int number of templates Meta returned
     *
     * @throws WhatsAppNotConnected|Exceptions\WhatsAppReauthRequired|Exceptions\WhatsAppApiException
     */
    public function sync(Shop $shop): int
    {
        $connection = $this->manageableConnection($shop);
        $waba = (string) $connection->waba_id;

        $metaTemplates = $this->fetchAll($waba, (string) $connection->access_token);

        foreach ($this->shopsSharing($waba) as $sharingShop) {
            $this->upsertShop($sharingShop, $metaTemplates);
        }

        return count($metaTemplates);
    }

    /** The shop's connection, or throw if templates can't be managed for it. */
    private function manageableConnection(Shop $shop): WhatsappConnection
    {
        $connection = $shop->whatsappConnection;

        if ($connection === null
            || $connection->status !== 'connected'
            || blank($connection->waba_id)
            || blank($connection->access_token)) {
            throw new WhatsAppNotConnected("WhatsApp is not connected for shop {$shop->id}.");
        }

        return $connection;
    }

    /**
     * GET /{waba}/message_templates, following paging.next to the end.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchAll(string $waba, string $token): array
    {
        $next = $this->graphUrl("{$waba}/message_templates")
            .'?fields=name,status,category,language,components&limit=100';

        $timeout = (int) config('whatsapp.http_timeout', 20);
        $all = [];

        // Guard against a pathological paging loop.
        for ($page = 0; $next !== null && $page < 100; $page++) {
            $data = $this->graphRequest(
                fn () => Http::withToken($token)->timeout($timeout)->get($next),
            );

            foreach ($data['data'] ?? [] as $template) {
                $all[] = (array) $template;
            }

            $cursor = data_get($data, 'paging.next');
            $next = is_string($cursor) && $cursor !== '' ? $cursor : null;
        }

        return $all;
    }

    /** Connected shops that share the WABA (includes the shop that triggered sync). */
    private function shopsSharing(string $waba): Collection
    {
        return Shop::query()
            ->whereHas('whatsappConnection', fn ($q) => $q
                ->where('waba_id', $waba)
                ->where('status', 'connected'))
            ->get();
    }

    /**
     * Upsert the WABA's templates into one shop and prune synced rows Meta no
     * longer returns. Drafts (and their local-only counters) are left alone.
     *
     * @param  array<int, array<string, mixed>>  $metaTemplates
     */
    private function upsertShop(Shop $shop, array $metaTemplates): void
    {
        $seen = [];

        foreach ($metaTemplates as $meta) {
            $name = (string) ($meta['name'] ?? '');
            $language = (string) ($meta['language'] ?? '');
            if ($name === '' || $language === '') {
                continue;
            }
            $seen[] = "{$name}|{$language}";

            // updateOrCreate leaves sends_count / last_used_at untouched.
            $shop->templates()->updateOrCreate(
                ['name' => $name, 'language' => $language],
                $this->toRow($meta),
            );
        }

        // Prune templates that were synced before but have since disappeared from
        // Meta (deleted upstream). A synced row is one with a meta id; local
        // drafts (no meta id) are never touched.
        $shop->templates()
            ->whereNotNull('meta_template_id')
            ->get()
            ->each(function ($template) use ($seen): void {
                if (! in_array("{$template->name}|{$template->language}", $seen, true)) {
                    $template->delete();
                }
            });
    }

    /**
     * Map one Meta template to our column values. rejection_reason is left out on
     * purpose: the list API doesn't return it, and the webhook is our authority
     * for it — so we clear it only when a template is (now) approved.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function toRow(array $meta): array
    {
        $components = (array) ($meta['components'] ?? []);
        $status = TemplateStatus::fromMeta((string) ($meta['status'] ?? ''));

        $row = [
            'category' => TemplateComponents::categoryFromMeta((string) ($meta['category'] ?? '')),
            'status' => $status,
            'body' => TemplateComponents::bodyText($components),
            'components' => $components,
            'meta_template_id' => isset($meta['id']) ? (string) $meta['id'] : null,
        ];

        if ($status === TemplateStatus::Approved) {
            $row['rejection_reason'] = null;
        }

        return $row;
    }

    // ---- Write side (item 22b) ---------------------------------------------

    /**
     * Save a local draft (create or update). No Meta call — drafts live only in
     * our table and keep their named {{variables}} until submitted.
     *
     * @param  array<string, mixed>  $input
     */
    public function saveDraft(Shop $shop, array $input, ?Template $existing = null): Template
    {
        // Keep any existing header — the editor doesn't carry the field, so without
        // this an edit would strip a synced template's header.
        $header = $existing ? TemplateComponents::find((array) $existing->components, 'HEADER') : null;

        $attributes = [
            'name' => (string) $input['name'],
            'category' => (string) $input['category'],
            'language' => (string) $input['language'],
            'status' => TemplateStatus::Draft,
            'body' => (string) $input['body'],
            'components' => TemplateComponents::buildComponents($input, positional: false, header: $header),
        ];

        if ($existing !== null) {
            $existing->update($attributes);

            return $existing;
        }

        return $shop->templates()->create($attributes);
    }

    /**
     * Submit a template for review. A draft (no meta id) is created on Meta; an
     * existing synced template is edited. Both resubmit and land in_review; the
     * row id is preserved so the caller keeps its reference.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws WhatsAppNotConnected|Exceptions\WhatsAppReauthRequired|Exceptions\WhatsAppApiException
     */
    public function submit(Shop $shop, Template $template, array $input): Template
    {
        $connection = $this->manageableConnection($shop);
        // Preserve the existing header (image/text) — the editor can't author one,
        // so resubmitting without this would strip it from the merchant's template.
        $header = TemplateComponents::find((array) $template->components, 'HEADER');
        $components = TemplateComponents::buildComponents($input, positional: true, header: $header);

        if (filled($template->meta_template_id)) {
            // Name and language are immutable on Meta; only category + components.
            $this->editMeta($connection, (string) $template->meta_template_id, (string) $input['category'], $components);
            $metaId = (string) $template->meta_template_id;
        } else {
            $metaId = $this->createMeta($connection, $input, $components);
        }

        $template->update([
            'name' => (string) $input['name'],
            'category' => (string) $input['category'],
            'language' => (string) $input['language'],
            'status' => TemplateStatus::InReview,
            'body' => TemplateComponents::bodyText($components),
            'components' => $components,
            'meta_template_id' => $metaId,
            'rejection_reason' => null,
        ]);

        return $template;
    }

    /**
     * Delete a template. A draft is just dropped locally. A synced one is deleted
     * on Meta — which removes it for EVERY shop on the WABA (Meta deletes by name).
     * Both reasons to pause first — this shop's automations/campaigns still send it,
     * and another shop on the WABA shares it — are collected and thrown together
     * (unless confirmed) so the merchant sees everything one confirm agrees to.
     *
     * @throws TemplateDeleteBlocked|WhatsAppNotConnected
     */
    public function delete(Shop $shop, Template $template, bool $confirm = false): void
    {
        if (blank($template->meta_template_id)) {
            $template->delete();

            return;
        }

        $connection = $this->manageableConnection($shop);
        $waba = (string) $connection->waba_id;
        $name = (string) $template->name;

        // Collect EVERY reason to confirm, not just the first that trips.
        $warnings = [];

        // Deleting a live template breaks any automation/campaign that sends it —
        // they reference it by name and nothing cascades. On confirm we detach
        // below so nothing is left pointing at a template that no longer exists.
        $usage = $this->usage->forName($shop, $name);
        $inUse = $usage['automations'] !== [] || $usage['campaigns'] !== [];
        if ($inUse) {
            $warnings[] = ['code' => 'template_in_use', 'used_by' => $usage];
        }

        $otherShops = $this->otherShopsUsing($waba, (int) $shop->id, $name);
        if ($otherShops !== []) {
            $warnings[] = ['code' => 'template_shared', 'shops' => $otherShops];
        }

        if ($warnings !== [] && ! $confirm) {
            throw new TemplateDeleteBlocked($warnings);
        }

        $this->deleteMeta($connection, $name);

        // Gone on Meta for the whole account → drop every sharing shop's row.
        Template::query()
            ->whereHas('shop.whatsappConnection', fn ($q) => $q->where('waba_id', $waba))
            ->where('name', $name)
            ->delete();

        if ($inUse) {
            $this->detachReferences($shop, $name);
        }
    }

    /**
     * After a confirmed delete, stop anything from trying to send the now-gone
     * template: pause the automations that used it, cancel its queued sends, and
     * log what happened. A merchant who confirms gets a working store, not a
     * silent time bomb of sends that fail days later.
     */
    private function detachReferences(Shop $shop, string $name): void
    {
        $paused = Automation::query()
            ->whereIn('id', $this->usage->automationIdsFor($shop, $name))
            ->where('status', 'active')
            ->update(['status' => 'paused']);

        $cancelled = $shop->scheduledSends()
            ->where('template_name', $name)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled', 'last_error' => 'Template deleted']);

        $shop->activityEvents()->create([
            'category' => 'template',
            'tone' => 'attention',
            'text' => "Template ‘{$name}’ was deleted — paused {$paused} automation(s) and cancelled {$cancelled} queued send(s) that used it.",
            'meta' => ['type' => 'template_deleted', 'template' => $name, 'paused' => $paused, 'cancelled' => $cancelled],
        ]);
    }

    /**
     * Send a test message from an approved template. Params are validated against
     * the template's send_spec so we never send params that don't match it.
     *
     * @param  array<string, mixed>  $params  {to, header_media?, header_text?, body?:{var:val}, buttons?:{index:val}}
     * @return string the sent message's wamid
     *
     * @throws TemplateNotApproved|TemplateParamsIncomplete|WhatsAppNotConnected
     */
    public function testSend(Shop $shop, Template $template, array $params): string
    {
        $connection = $this->manageableConnection($shop);

        if (! ($template->status?->canSend() ?? false)) {
            throw new TemplateNotApproved("Template '{$template->name}' is not approved for this shop.");
        }

        $recipient = $this->phoneNumber->normalize($shop, (string) ($params['to'] ?? ''));

        $spec = $template->send_spec;
        if (! TemplateComponents::paramsComplete($spec, $params)) {
            throw new TemplateParamsIncomplete('Fill in every value the template needs before sending.');
        }

        // A test send skips the consent gate, so it may only reach one of the
        // merchant's own saved test numbers.
        $this->assertTestNumber($connection, $recipient);

        // Rate-limit real sends per shop so a stuck UI can't fire a burst.
        $this->throttleTestSend($shop);

        $wamid = $this->cloudApi->sendTemplate(
            $connection,
            $recipient,
            (string) $template->name,
            (string) $template->language,
            TemplateComponents::buildSendComponents($spec, $params),
        );

        $template->forceFill([
            'sends_count' => (int) $template->sends_count + 1,
            'last_used_at' => now(),
        ])->save();

        // Audit every test send. The recipient is masked — no full number is stored.
        $shop->activityEvents()->create([
            'category' => 'system',
            'tone' => 'info',
            'text' => "Test message sent from template “{$template->name}”.",
            'meta' => [
                'type' => 'template_test_send',
                'template' => $template->name,
                'to' => PhoneMask::mask($recipient),
                'wamid' => $wamid,
            ],
        ]);

        return $wamid;
    }

    private function assertTestNumber(WhatsappConnection $connection, string $recipient): void
    {
        $numbers = (array) ($connection->test_numbers ?? []);

        if (! in_array($recipient, $numbers, true)) {
            throw new NotATestNumber($numbers === []
                ? 'Add a test number in WhatsApp settings before sending a test.'
                : 'Test messages can only be sent to your saved test numbers.');
        }
    }

    private function throttleTestSend(Shop $shop): void
    {
        $key = 'wa-test-send:'.$shop->id;

        if (RateLimiter::tooManyAttempts($key, self::TEST_SEND_MAX_PER_MINUTE)) {
            throw new TestSendThrottled(RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, self::TEST_SEND_DECAY_SECONDS);
    }

    /** POST /{waba}/message_templates — submit a new template for review. */
    private function createMeta(WhatsappConnection $connection, array $input, array $components): string
    {
        $data = $this->graphRequest(fn () => $this->client($connection)
            ->post($this->graphUrl($connection->waba_id.'/message_templates'), [
                'name' => trim((string) $input['name']),
                'language' => (string) $input['language'],
                'category' => strtoupper((string) $input['category']),
                'components' => $components,
            ]));

        return (string) ($data['id'] ?? '');
    }

    /** POST /{template-id} — edit an existing template (resubmits for review). */
    private function editMeta(WhatsappConnection $connection, string $metaId, string $category, array $components): void
    {
        $this->graphRequest(fn () => $this->client($connection)
            ->post($this->graphUrl($metaId), [
                'category' => strtoupper($category),
                'components' => $components,
            ]));
    }

    /** DELETE /{waba}/message_templates?name= — removes every language. */
    private function deleteMeta(WhatsappConnection $connection, string $name): void
    {
        $this->graphRequest(fn () => $this->client($connection)
            ->delete($this->graphUrl($connection->waba_id.'/message_templates').'?name='.urlencode($name)));
    }

    /**
     * Domains of OTHER connected shops on the WABA that have this template — the
     * stores a Meta delete would also affect.
     *
     * @return array<int, string>
     */
    private function otherShopsUsing(string $waba, int $exceptShopId, string $name): array
    {
        return Template::query()
            ->whereHas('shop.whatsappConnection', fn ($q) => $q
                ->where('waba_id', $waba)
                ->where('status', 'connected'))
            ->where('name', $name)
            ->where('shop_id', '!=', $exceptShopId)
            ->whereNotNull('meta_template_id')
            ->with('shop')
            ->get()
            ->map(fn (Template $t) => $t->shop?->domain)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function client(WhatsappConnection $connection): PendingRequest
    {
        return Http::withToken((string) $connection->access_token)
            ->timeout((int) config('whatsapp.http_timeout', 20))
            ->asJson();
    }
}
