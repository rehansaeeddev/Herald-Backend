<?php

namespace App\Services\Shopify;

use App\Jobs\SyncShopDetails;
use App\Jobs\SyncShopifyCatalog;
use App\Models\Shop;
use App\Services\Shopify\Exceptions\InvalidSessionToken;
use App\Services\Shopify\Exceptions\ShopifyAuthException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Turns a session token into an installed Shop.
 *
 * With Shopify managed installation there is no separate OAuth install
 * route: the first time we see a shop (or after it reinstalls, or when its
 * refresh token has run out) we exchange the session token for an offline
 * access token right here.
 */
final class ShopAuthenticator
{
    public function __construct(
        private readonly SessionTokenVerifier $verifier,
        private readonly ShopifyOAuth $oauth,
    ) {}

    /**
     * @throws InvalidSessionToken
     * @throws ShopifyAuthException
     * @throws LockTimeoutException
     */
    public function authenticate(string $sessionToken): Shop
    {
        $domain = $this->verifier->verify($sessionToken)['shop'];

        $shop = Shop::query()->where('domain', $domain)->first();

        if ($shop?->hasUsableToken()) {
            return $shop;
        }

        // Two requests can arrive at once for a brand-new shop; only one exchanges.
        return Cache::lock("shopify:install:{$domain}", 30)->block(15, function () use ($domain, $sessionToken) {
            $shop = Shop::query()->where('domain', $domain)->first();

            if ($shop?->hasUsableToken()) {
                return $shop;
            }

            $token = $this->oauth->exchange($domain, $sessionToken);

            $shop ??= new Shop(['domain' => $domain]);
            $isFreshInstall = ! $shop->exists || $shop->uninstalled_at !== null;

            $shop->applyAccessToken($token);
            $shop->uninstalled_at = null;

            if ($isFreshInstall) {
                $shop->installed_at = now();
            }

            $shop->save();

            if ($isFreshInstall) {
                // Pull the shop's profile (name, currency, timezone, country).
                SyncShopDetails::dispatch($shop->id);
                // Mirror the whole catalog once; webhooks keep it fresh afterwards.
                SyncShopifyCatalog::dispatch($shop->id);
            }

            return $shop;
        });
    }
}
