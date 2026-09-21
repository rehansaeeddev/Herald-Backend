<?php

namespace App\Services\Shopify;

use App\Models\Shop;
use App\Services\Shopify\Exceptions\ShopifyApiException;

/**
 * Shopify Billing API (item 49). Creates recurring app subscriptions and reads
 * their live status. Plans come from config/herald.php — this never invents one.
 */
final class Billing
{
    public function __construct(private readonly AdminApi $admin) {}

    /**
     * Start a subscription for a config plan.
     *
     * @param  array<string, mixed>  $plan
     * @return array{id: string, confirmation_url: string}
     *
     * @throws ShopifyApiException
     */
    public function createSubscription(Shop $shop, array $plan): array
    {
        $mutation = <<<'GQL'
        mutation Create($name: String!, $returnUrl: URL!, $test: Boolean!, $trialDays: Int, $lineItems: [AppSubscriptionLineItemInput!]!) {
          appSubscriptionCreate(name: $name, returnUrl: $returnUrl, test: $test, trialDays: $trialDays, lineItems: $lineItems) {
            appSubscription { id status }
            confirmationUrl
            userErrors { field message }
          }
        }
        GQL;

        $data = $this->admin->graphql($shop, $mutation, [
            'name' => $plan['name'],
            'returnUrl' => $this->returnUrl($shop),
            'test' => (bool) config('herald.billing.test'),
            'trialDays' => (int) ($plan['trial_days'] ?? 0),
            'lineItems' => [[
                'plan' => [
                    'appRecurringPricingDetails' => [
                        'price' => ['amount' => (float) $plan['amount'], 'currencyCode' => $plan['currency']],
                        'interval' => $plan['interval'],
                    ],
                ],
            ]],
        ]);

        $result = $data['appSubscriptionCreate'] ?? [];

        if (! empty($result['userErrors'])) {
            throw new ShopifyApiException('appSubscriptionCreate: '.json_encode($result['userErrors']));
        }

        return [
            'id' => (string) ($result['appSubscription']['id'] ?? ''),
            'confirmation_url' => (string) ($result['confirmationUrl'] ?? ''),
        ];
    }

    /**
     * The live status of a subscription, lowercased (active | pending | cancelled
     * | declined | frozen | expired), or null if Shopify no longer knows it.
     *
     * @throws ShopifyApiException
     */
    public function subscriptionStatus(Shop $shop, string $id): ?string
    {
        $query = <<<'GQL'
        query Status($id: ID!) {
          node(id: $id) { ... on AppSubscription { status } }
        }
        GQL;

        $data = $this->admin->graphql($shop, $query, ['id' => $id]);
        $status = $data['node']['status'] ?? null;

        return $status !== null ? strtolower((string) $status) : null;
    }

    /** Deep-link back into the embedded app in the Shopify admin after approval. */
    private function returnUrl(Shop $shop): string
    {
        return "https://{$shop->domain}/admin/apps/".config('shopify.api_key').'/app/billing';
    }
}
