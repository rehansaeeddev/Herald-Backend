<?php

namespace App\Services\Shopify;

use App\Models\Shop;
use App\Services\Shopify\Exceptions\ShopifyApiException;
use App\Services\Shopify\Exceptions\ShopifyReauthRequired;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use stdClass;

/** Shopify Admin GraphQL API client. */
final class AdminApi
{
    public function __construct(private readonly AccessTokens $tokens) {}

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed> the "data" part of the response
     *
     * @throws ShopifyApiException
     * @throws ShopifyReauthRequired
     */
    public function graphql(Shop $shop, string $query, array $variables = []): array
    {
        $version = (string) config('shopify.api_version');
        $accessToken = $this->tokens->fresh($shop);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout((int) config('shopify.http_timeout', 20))
                ->withHeaders(['X-Shopify-Access-Token' => $accessToken])
                ->post("https://{$shop->domain}/admin/api/{$version}/graphql.json", [
                    'query' => $query,
                    // GraphQL expects an object, never a JSON array.
                    'variables' => $variables === [] ? new stdClass : $variables,
                ]);
        } catch (ConnectionException $e) {
            throw new ShopifyApiException('Could not reach Shopify: '.$e->getMessage(), previous: $e);
        }

        if ($response->status() === 401) {
            $shop->forgetTokens();

            throw new ShopifyReauthRequired("Shopify rejected the access token for {$shop->domain}.");
        }

        if (! $response->successful()) {
            throw new ShopifyApiException(
                "Shopify Admin API returned HTTP {$response->status()}.",
                $response->status(),
            );
        }

        $errors = $response->json('errors');

        if (! empty($errors)) {
            throw new ShopifyApiException('Shopify GraphQL error: '.json_encode($errors));
        }

        return (array) ($response->json('data') ?? []);
    }
}
