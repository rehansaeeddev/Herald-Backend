<?php

namespace App\Console\Commands;

use App\Enums\TemplateStatus;
use App\Models\Shop;
use Illuminate\Console\Command;

/**
 * DEV ONLY. Marks a shop's templates approved in Herald's own DB so local test
 * sends pass the approval gate (`assertTemplateAllowed`). This does NOT approve
 * anything at Meta — a real send still needs real Meta approval.
 *
 * It refuses to run outside `local`/`development`, so the shortcut can never be
 * used against a production database (guarded by a test).
 */
class DevApproveTemplates extends Command
{
    protected $signature = 'herald:dev-approve-templates {shop? : Shop domain or id; omit to do every shop}';

    protected $description = 'DEV ONLY: mark a shop\'s templates approved locally so test sends pass the gate (never approves at Meta).';

    public function handle(): int
    {
        if (! app()->environment(['local', 'development'])) {
            $this->error('Refused: herald:dev-approve-templates only runs in the local or development environment.');
            $this->error('Templates must be approved by Meta in production — there is no shortcut for that.');

            return self::FAILURE;
        }

        $shopArg = $this->argument('shop');
        $shops = $shopArg
            ? Shop::query()->where('domain', $shopArg)->orWhere('id', $shopArg)->get()
            : Shop::query()->get();

        if ($shops->isEmpty()) {
            $this->warn('No matching shops.');

            return self::SUCCESS;
        }

        $total = 0;
        foreach ($shops as $shop) {
            $total += $shop->templates()->update(['status' => TemplateStatus::Approved->value]);
        }

        $this->info("Marked {$total} template(s) approved across {$shops->count()} shop(s).");
        $this->warn('DEV SHORTCUT: approved only in Herald\'s DB, not at Meta. Live sends still require real Meta approval.');

        return self::SUCCESS;
    }
}
