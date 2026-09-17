<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\TemplateManager;
use Illuminate\Console\Command;

/**
 * Sync WhatsApp message templates from Meta into our tables. Templates are
 * WABA-scoped, so we sync once per distinct WABA (not per shop) — TemplateManager
 * writes the result into every shop that shares the account.
 */
class SyncWhatsAppTemplates extends Command
{
    protected $signature = 'whatsapp:sync-templates {shop? : Shop id or myshopify domain (default: all connected)}';

    protected $description = 'Sync WhatsApp message templates from Meta into the local tables.';

    public function handle(TemplateManager $templates): int
    {
        $shops = $this->targetShops();

        if ($shops->isEmpty()) {
            $this->warn('No connected shop with a WABA to sync.');

            return self::SUCCESS;
        }

        $synced = 0;
        $failed = 0;

        foreach ($shops as $shop) {
            try {
                $count = $templates->sync($shop);
                $synced++;
                $this->line("  {$shop->domain}: {$count} templates");
            } catch (WhatsAppApiException $e) {
                $failed++;
                $this->error("  {$shop->domain}: {$e->getMessage()}");
            }
        }

        $this->info("WhatsApp templates — synced {$synced} account(s), {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * One shop per distinct WABA. For an explicit argument, just that shop;
     * otherwise the first connected shop of each WABA (the sync fans out to the
     * rest).
     *
     * @return \Illuminate\Support\Collection<int, Shop>
     */
    private function targetShops(): \Illuminate\Support\Collection
    {
        if ($argument = $this->argument('shop')) {
            $shop = Shop::query()
                ->where('id', $argument)
                ->orWhere('domain', $argument)
                ->first();

            return $shop ? collect([$shop]) : collect();
        }

        return WhatsappConnection::query()
            ->where('status', 'connected')
            ->whereNotNull('waba_id')
            ->with('shop')
            ->get()
            ->unique('waba_id')
            ->map(fn (WhatsappConnection $c) => $c->shop)
            ->filter()
            ->values();
    }
}
