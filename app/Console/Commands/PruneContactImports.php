<?php

namespace App\Console\Commands;

use App\Models\ContactImport;
use Illuminate\Console\Command;

/**
 * Delete contact import records older than 30 days. Their per-row reports hold
 * (masked) phone data, so we don't retain them indefinitely.
 */
class PruneContactImports extends Command
{
    protected $signature = 'contacts:prune-imports {--days=30}';

    protected $description = 'Delete contact import records (and their reports) older than N days (default 30).';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $deleted = ContactImport::query()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->info("Pruned {$deleted} contact import(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
