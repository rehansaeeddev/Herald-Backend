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
