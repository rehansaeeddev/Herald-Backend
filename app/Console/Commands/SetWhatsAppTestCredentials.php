<?php

namespace App\Console\Commands;

use App\Models\Shop;
use Illuminate\Console\Command;

/**
 * Local-dev helper: point a shop's WhatsApp connection at a Meta test number
 * and token, so the Cloud API client can be exercised end to end before the
 * real connect flow (item 17) exists. The token is stored encrypted.
 */
class SetWhatsAppTestCredentials extends Command
{
    protected $signature = 'whatsapp:set-test-credentials
        {shop : Shop domain (or numeric id)}
        {phone_number_id : Meta phone number id}
        {access_token : Meta access token (stored encrypted)}
        {--waba= : WABA id}
        {--name= : Display name}';

    protected $description = 'Store a test WhatsApp number and token on a shop\'s connection (local dev).';

    public function handle(): int
    {
        $key = (string) $this->argument('shop');

        $shop = Shop::query()
            ->where('domain', $key)
            ->when(ctype_digit($key), fn ($q) => $q->orWhere('id', (int) $key))
            ->first();

        if ($shop === null) {
            $this->error("No shop found for \"{$key}\".");

            return self::FAILURE;
        }

        $connection = $shop->whatsappConnection()->updateOrCreate([], array_filter([
            'status' => 'connected',
            'connected_via' => 'manual',
            'phone_number_id' => (string) $this->argument('phone_number_id'),
            'access_token' => (string) $this->argument('access_token'),
            'waba_id' => $this->option('waba'),
            'display_name' => $this->option('name'),
        ], fn ($value) => $value !== null));

        $this->info("Stored test WhatsApp credentials on {$shop->domain} (phone_number_id {$connection->phone_number_id}).");
        $this->warn('Local dev only — never store a production token this way.');

        return self::SUCCESS;
    }
}
