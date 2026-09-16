<?php

namespace App\Services\Shopify;

use App\Models\Shop;
use App\Services\Shopify\Exceptions\ShopifyAuthException;
use App\Services\Shopify\Exceptions\ShopifyReauthRequired;
use Illuminate\Support\Facades\Cache;

/**
 * Hands out a valid offline access token for a shop, refreshing it when it
 * has expired. Works outside a request too (queued jobs, webhooks).
 */
final class AccessTokens
{
    public function __construct(private readonly ShopifyOAuth $oauth) {}

    /**
     * @throws ShopifyReauthRequired
     * @throws ShopifyAuthException
     */
    public function fresh(Shop $shop): string
    {
        $this->ensureRefreshable($shop);

        if (! $shop->accessTokenNeedsRefresh()) {
            return $shop->access_token;
        }

        // Shopify rotates the refresh token on every refresh, so only one
        // process may refresh a given shop at a time.
        return Cache::lock("shopify:refresh:{$shop->id}", 30)->block(15, function () use ($shop) {
            $shop->refresh();
            $this->ensureRefreshable($shop);

            if (! $shop->accessTokenNeedsRefresh()) {
                return $shop->access_token; // refreshed by another process meanwhile
            }

            try {
                $token = $this->oauth->refresh($shop->domain, $shop->refresh_token);
            } catch (ShopifyAuthException $e) {
                if (! $e->isRejected()) {
                    throw $e;
                }

                // Refresh token revoked/invalid: drop the tokens so the next
                // session token triggers a fresh token exchange.
                $shop->forgetTokens();

                throw new ShopifyReauthRequired("Shopify rejected the refresh token for {$shop->domain}.", previous: $e);
            }

            $shop->applyAccessToken($token);
            $shop->save();

            return $shop->access_token;
        });
    }

    private function ensureRefreshable(Shop $shop): void
    {
        if (! $shop->isInstalled()) {
            throw new ShopifyReauthRequired("Shop {$shop->domain} has no access token.");
        }

        if ($shop->accessTokenNeedsRefresh() && ! $shop->canRefresh()) {
            throw new ShopifyReauthRequired("The refresh token for {$shop->domain} has expired.");
        }
    }
}
