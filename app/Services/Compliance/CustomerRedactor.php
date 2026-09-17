<?php

namespace App\Services\Compliance;

use App\Models\Checkout;
use App\Models\Contact;
use App\Models\Order;
use App\Models\Shop;
use App\Services\WhatsApp\Exceptions\CountryCodeRequired;
use App\Services\WhatsApp\Exceptions\InvalidPhoneNumber;
use App\Services\WhatsApp\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Resolves a Shopify customer (from a GDPR webhook payload) to the local
 * contact(s) that hold their data, so customers/redact and customers/data_request
 * can act on them. Shopify identifies the customer by id / email / phone; Herald
 * keys contacts by wa_id (E.164 digits), so we match on any of:
 *   1. shopify_customer_id == gid://shopify/Customer/{id}
 *   2. email (case-insensitive)
 *   3. phone → normalized wa_id
 * Empty payload fields are skipped, and with no usable field nothing is matched.
 */
class CustomerRedactor
{
    public function __construct(private readonly PhoneNumber $phoneNumber) {}

    /**
     * @param  array<string, mixed>  $payload  the webhook body (customer.{id,email,phone})
     * @return Collection<int, Contact>
     */
    public function matchContacts(Shop $shop, array $payload): Collection
    {
        return $this->matched($shop->contacts(), $shop, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Collection<int, Checkout>
     */
    public function matchCheckouts(Shop $shop, array $payload): Collection
    {
        return $this->matched($shop->checkouts(), $shop, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Collection<int, Order>
     */
    public function matchOrders(Shop $shop, array $payload): Collection
    {
        return $this->matched($shop->orders(), $shop, $payload);
    }

    /**
     * Rows (contacts / checkouts / orders — all carry shopify_customer_id, email
     * and wa_id) belonging to the customer in the payload. Empty payload fields
     * are skipped; with no usable field, nothing matches.
     *
     * @param  HasMany<Model>  $relation
     * @param  array<string, mixed>  $payload
     * @return Collection<int, Model>
     */
    private function matched($relation, Shop $shop, array $payload): Collection
    {
        $customerId = data_get($payload, 'customer.id');
        $email = data_get($payload, 'customer.email');
        $phone = data_get($payload, 'customer.phone');
        $waId = filled($phone) ? $this->normalize($shop, (string) $phone) : null;

        if (blank($customerId) && blank($email) && $waId === null) {
            return collect();
        }

        return $relation
            ->where(function ($query) use ($customerId, $email, $waId) {
                if (filled($customerId)) {
                    $query->orWhere('shopify_customer_id', 'gid://shopify/Customer/'.$customerId)
                        ->orWhere('shopify_customer_id', (string) $customerId);
                }
                if (filled($email)) {
                    $query->orWhereRaw('LOWER(email) = ?', [mb_strtolower((string) $email)]);
                }
                if ($waId !== null) {
                    $query->orWhere('wa_id', $waId);
                }
            })
            ->get();
    }

    private function normalize(Shop $shop, string $phone): ?string
    {
        try {
            return $this->phoneNumber->normalize($shop, $phone);
        } catch (CountryCodeRequired|InvalidPhoneNumber) {
            return null;
        }
    }
}
