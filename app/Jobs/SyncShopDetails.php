<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Services\Shopify\AdminApi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pulls a shop's profile from Shopify after install/reinstall — name, currency,
 * timezone, and the country code that seeds phone-number parsing. Best-effort.
 */
class SyncShopDetails implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly int $shopId) {}

    public function handle(AdminApi $api): void
    {
        $shop = Shop::find($this->shopId);
        if ($shop === null || ! $shop->hasUsableToken()) {
            return;
        }

        try {
            $data = $api->graphql($shop, <<<'GQL'
                query {
                    shop {
                        name
                        currencyCode
                        ianaTimezone
                        billingAddress { countryCodeV2 }
                    }
                }
            GQL);
        } catch (Throwable $e) {
            // Best-effort — never break install/start; the lazy fetch retries.
            Log::warning('SyncShopDetails failed for shop '.$this->shopId.': '.$e->getMessage());

            return;
        }

        $shop->update(array_filter([
            'name' => data_get($data, 'shop.name'),
            'currency' => data_get($data, 'shop.currencyCode'),
            'timezone' => data_get($data, 'shop.ianaTimezone'),
            'country_code' => data_get($data, 'shop.billingAddress.countryCodeV2'),
        ], fn ($value) => $value !== null));
    }
}
