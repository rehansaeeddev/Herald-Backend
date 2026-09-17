<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\SyncShopDetails;
use App\Services\Shopify\AdminApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class SyncShopDetailsTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    public function test_it_stores_the_shop_profile_from_shopify(): void
    {
        $this->configureShopify();
        $shop = $this->installedShop();

        Http::fake([$this->graphqlUrl() => Http::response(['data' => ['shop' => [
            'name' => 'Ovee Lab',
            'currencyCode' => 'PKR',
            'ianaTimezone' => 'Asia/Karachi',
            'billingAddress' => ['countryCodeV2' => 'PK'],
        ]]])]);

        (new SyncShopDetails($shop->id))->handle(app(AdminApi::class));

        $shop->refresh();
        $this->assertSame('Ovee Lab', $shop->name);
        $this->assertSame('PKR', $shop->currency);
        $this->assertSame('Asia/Karachi', $shop->timezone);
        $this->assertSame('PK', $shop->country_code);
    }
}
