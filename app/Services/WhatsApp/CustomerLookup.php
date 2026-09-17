<?php

namespace App\Services\WhatsApp;

use App\Models\Shop;
use App\Services\Shopify\AdminApi;
use App\Services\Shopify\Exceptions\ShopifyApiException;
use App\Services\Shopify\Exceptions\ShopifyReauthRequired;

/**
 * Searches Shopify customers (for the "new conversation" picker) and matches an
 * inbound number to a customer for contact enrichment. Reading customer phones
 * needs Protected Customer Data Access; without it we degrade gracefully.
 */
class CustomerLookup
{
    private const SEARCH = <<<'GQL'
        query SearchCustomers($query: String!) {
            customers(first: 15, query: $query) {
                edges { node { id firstName lastName phone numberOfOrders } }
            }
        }
    GQL;

    private const MATCH = <<<'GQL'
        query MatchCustomer($query: String!) {
            customers(first: 1, query: $query) {
                edges { node { id firstName lastName numberOfOrders } }
            }
        }
    GQL;

    public function __construct(private readonly AdminApi $admin) {}

    /**
     * @return array{customers: array<int, array<string, mixed>>, error?: string}
     */
    public function search(Shop $shop, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['customers' => []];
        }

        try {
            $data = $this->admin->graphql($shop, self::SEARCH, ['query' => $query]);
        } catch (ShopifyReauthRequired) {
            return ['customers' => [], 'error' => 'Shopify authorization expired — reopen the app.'];
        } catch (ShopifyApiException $e) {
            return ['customers' => [], 'error' => $this->explain($e)];
        }

        $customers = [];
        foreach (data_get($data, 'customers.edges', []) as $edge) {
            $node = $edge['node'] ?? [];
            if (empty($node['phone'])) {
                continue; // can't WhatsApp without a number
            }
            $customers[] = [
                'id' => $node['id'],
                'name' => $this->fullName($node) ?: 'Customer',
                'phone' => $node['phone'],
                'orders_count' => (int) ($node['numberOfOrders'] ?? 0),
            ];
        }

        return ['customers' => $customers];
    }

    /**
     * Match an inbound wa_id to a Shopify customer by phone. Best-effort.
     *
     * @return array{id: string, name: string, orders_count: int}|null
     */
    public function matchByPhone(Shop $shop, string $waId): ?array
    {
        try {
            $data = $this->admin->graphql($shop, self::MATCH, ['query' => 'phone:+'.$waId]);
        } catch (ShopifyApiException|ShopifyReauthRequired) {
            return null;
        }

        $node = data_get($data, 'customers.edges.0.node');
        if ($node === null) {
            return null;
        }

        return [
            'id' => (string) $node['id'],
            'name' => $this->fullName($node),
            'orders_count' => (int) ($node['numberOfOrders'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function fullName(array $node): string
    {
        return trim(((string) ($node['firstName'] ?? '')).' '.((string) ($node['lastName'] ?? '')));
    }

    private function explain(ShopifyApiException $e): string
    {
        if (preg_match('/Customer object|protected|not approved|ACCESS_DENIED/i', $e->getMessage())) {
            return 'Customer search needs Protected Customer Data Access (Partner Dashboard → API access). Use manual entry for now.';
        }

        return 'Customer search failed.';
    }
}
