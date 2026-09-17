<?php

namespace App\Console\Commands;

use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Connector;
use Illuminate\Console\Command;

/**
 * Daily: health-check every connected WhatsApp token and refresh any with a
 * real expiry inside the threshold. Invalid tokens are flagged reauth_required
 * by the health check. Scheduled in routes/console.php.
 */
class RefreshWhatsAppTokens extends Command
{
    protected $signature = 'whatsapp:refresh-tokens';

    protected $description = 'Health-check connected WhatsApp tokens and refresh any nearing expiry.';

    public function handle(Connector $connector): int
    {
        $checked = 0;
        $refreshed = 0;
        $reauth = 0;

        WhatsappConnection::query()
            ->with('shop')
            ->where('status', 'connected')
            ->whereNotNull('access_token')
            ->each(function (WhatsappConnection $connection) use ($connector, &$checked, &$refreshed, &$reauth) {
                $checked++;

                if (! $connector->healthCheck($connection)) {
                    $reauth++;

                    return;
                }

                if ($connector->refreshTokenIfNeeded($connection)) {
                    $refreshed++;
                }
            });

        $this->info("WhatsApp tokens — checked {$checked}, refreshed {$refreshed}, flagged {$reauth} for reauth.");

        return self::SUCCESS;
    }
}
