<?php

namespace App\Services\WhatsApp;

use App\Enums\TemplateStatus;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Concerns\InteractsWithGraphApi;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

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

    /**
     * Pull the WABA's templates from Meta and upsert them into every shop that
     * shares the account.
     *
     * @return int  number of templates Meta returned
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
}
