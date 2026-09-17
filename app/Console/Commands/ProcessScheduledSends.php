<?php

namespace App\Console\Commands;

use App\Services\Commerce\SendQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Drains the automation/campaign send queue (item 34). Scheduled every minute;
 * replaces the Node poller. All the send safety lives in SendQueue.
 */
class ProcessScheduledSends extends Command
{
    protected $signature = 'herald:process-scheduled-sends';

    protected $description = 'Send due scheduled_sends (automations + campaigns) safely and exactly once.';

    public function handle(SendQueue $queue): int
    {
        $totals = $queue->drain();

        Log::info('Scheduled sends drained.', $totals); // counts only — no names/phones
        $this->info(json_encode($totals));

        return self::SUCCESS;
    }
}
