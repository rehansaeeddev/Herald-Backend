<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Refresh + health-check WhatsApp tokens daily (item 17).
Schedule::command('whatsapp:refresh-tokens')->daily();

// Sync WhatsApp message templates from Meta daily (item 22a). The webhook keeps
// statuses live between runs; this catches anything missed and prunes deletions.
Schedule::command('whatsapp:sync-templates')->daily();

// Delete contact import records (with their masked-phone reports) after 30 days
// (item 24, data minimisation).
Schedule::command('contacts:prune-imports')->daily();

// Delete Shopify webhook rejection records after 48h (dashboard health signal).
Schedule::command('webhooks:prune-rejections')->daily();

// Delete archived WhatsApp media past its retention window (item 53), bounding
// per-shop storage. Marks those messages unavailable so the inbox stays honest.
Schedule::command('whatsapp:prune-media')->daily();

// Check the configured AI model still exists in the provider catalogue (item 42)
// so a stale model id surfaces on the dashboard, not as a 404 at reply time.
Schedule::command('ai:check-model')->hourly();

// Heal the product-catalog mirror (item 65). Webhooks keep it live; the daily
// delta re-pulls recent changes a webhook may have dropped, and the weekly full
// sweep also prunes products deleted in Shopify.
Schedule::command('herald:reconcile-catalog')->daily()->withoutOverlapping(30)->onOneServer();
Schedule::command('herald:reconcile-catalog --full')->weekly()->withoutOverlapping(60)->onOneServer();

// Drain the automation/campaign send queue every minute (item 34). withoutOverlapping(10)
// caps the run lock at 10 min so a crashed run can't block the queue for the default
// 24h; onOneServer keeps a single scheduler firing it across replicas.
Schedule::command('herald:process-scheduled-sends')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();
