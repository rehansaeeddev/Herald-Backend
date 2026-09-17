<?php

namespace App\Services\Shopify;

use App\Models\Shop;
use App\Services\Commerce\AutomationScheduler;
use App\Services\Commerce\RecoveryScheduler;
use App\Services\WhatsApp\Exceptions\CountryCodeRequired;
use App\Services\WhatsApp\Exceptions\InvalidPhoneNumber;
use App\Services\WhatsApp\PhoneNumber;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Ingests Shopify checkout and order webhooks into the checkouts/orders tables
 * (item 27). Deliberately thin and topic-agnostic: create/update/paid all flow
 * through the same upsert; the differences are just payload field values.
 *
 * Every customer field is optional — without Protected Customer Data approval,
 * Shopify redacts customer/phone/email, so the mapping must tolerate their
 * absence and never throw.
 */
class CommerceIngest
{
    public function __construct(
        private readonly PhoneNumber $phoneNumber,
        private readonly RecoveryScheduler $recovery,
        private readonly AutomationScheduler $automations,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  bool  $enqueueRecovery  false for a backfill, so importing old carts never queues sends
     */
    public function upsertCheckout(Shop $shop, array $payload, bool $enqueueRecovery = true): void
    {
        $checkoutId = (string) (data_get($payload, 'id') ?? data_get($payload, 'token') ?? '');
        if ($checkoutId === '') {
            return;
        }

        $checkout = $shop->checkouts()->firstOrNew(['checkout_id' => $checkoutId]);

        $updatedAt = $this->date(data_get($payload, 'updated_at'));
        if ($this->isStale($checkout->shopify_updated_at, $updatedAt)) {
            return;
        }

        $completedAt = $this->date(data_get($payload, 'completed_at'));
        $phone = $this->pickPhone($payload);
        $currency = data_get($payload, 'currency') ?? data_get($payload, 'presentment_currency');

        $checkout->fill([
            'shopify_customer_id' => $this->customerId($payload),
            'customer_name' => $this->pickName($payload),
            'phone' => $phone,
            'wa_id' => $this->normalizeWaId($shop, $phone),
            'email' => data_get($payload, 'email'),
            'line_items' => $this->pickLineItems($payload),
            'total_cents' => Money::toMinorUnits(data_get($payload, 'total_price'), $currency),
            'currency' => $currency,
            'abandoned_at' => $this->date(data_get($payload, 'updated_at') ?? data_get($payload, 'created_at')) ?? now(),
            'shopify_updated_at' => $updatedAt,
        ]);

        // A completed checkout is recovered; never downgrade a recovered one.
        if ($completedAt !== null) {
            $checkout->status = 'recovered';
            $checkout->recovered_at = $completedAt;
        } elseif ($checkout->status !== 'recovered') {
            $checkout->status = 'open';
        }

        $checkout->save();

        // Enqueue cart-recovery sends (guarded internally on open + wa_id). Skipped
        // for a backfill so importing old carts never messages those customers.
        if ($enqueueRecovery) {
            $this->recovery->scheduleForCheckout($shop, $checkout);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  bool  $fireAutomations  false for a backfill, so importing old orders never queues sends
     */
    public function upsertOrder(Shop $shop, array $payload, bool $fireAutomations = true): void
    {
        $orderId = (string) (data_get($payload, 'id') ?? '');
        if ($orderId === '') {
            return;
        }

        $order = $shop->orders()->firstOrNew(['order_id' => $orderId]);

        // Captured before fill() to drive the order-based automation triggers.
        $wasNew = ! $order->exists;
        $previousFulfillment = $order->fulfillment_status;

        $updatedAt = $this->date(data_get($payload, 'updated_at'));
        if ($this->isStale($order->shopify_updated_at, $updatedAt)) {
            return;
        }

        $phone = $this->pickPhone($payload);
        $currency = data_get($payload, 'currency') ?? data_get($payload, 'presentment_currency');

        $order->fill([
            'order_number' => $this->orderNumber($payload),
            'shopify_customer_id' => $this->customerId($payload),
            'customer_name' => $this->pickName($payload),
            'phone' => $phone,
            'wa_id' => $this->normalizeWaId($shop, $phone),
            'email' => data_get($payload, 'email'),
            'line_items' => $this->pickLineItems($payload),
            'total_cents' => Money::toMinorUnits(data_get($payload, 'total_price'), $currency),
            'currency' => $currency,
            'financial_status' => data_get($payload, 'financial_status'),
            'fulfillment_status' => data_get($payload, 'fulfillment_status'),
            'checkout_id' => $this->stringOrNull(data_get($payload, 'checkout_id') ?? data_get($payload, 'checkout_token')),
            'processed_at' => $this->date(data_get($payload, 'processed_at')) ?? now(),
            'shopify_updated_at' => $updatedAt,
        ]);

        // Once COD, always COD; cod_status is never inferred from the webhook.
        $order->is_cod = ($order->is_cod ?? false) || $this->isCod($payload);

        $order->save();

        $this->flipRecoveredCheckout($shop, $payload, $orderId);

        // The cart converted — cancel its still-pending recovery sends.
        $this->recovery->cancelForCheckout($shop, [
            $this->stringOrNull(data_get($payload, 'checkout_id')),
            $this->stringOrNull(data_get($payload, 'checkout_token')),
        ]);

        // Order-based automations (item 31). Suppressed for a backfill so
        // importing old orders never messages those customers.
        if ($fireAutomations) {
            if (filled(data_get($payload, 'cancelled_at'))) {
                // A cancelled order stops any sends that haven't gone out yet.
                $this->automations->cancelForOrder($shop, $orderId);
            } else {
                $this->automations->fireOrderTriggers($shop, $order, $wasNew, $previousFulfillment);
            }
        }
    }

    /**
     * Flip the matching open checkout to recovered. The order may reference the
     * checkout by id OR token, so match on both.
     *
     * @param  array<string, mixed>  $payload
     */
    private function flipRecoveredCheckout(Shop $shop, array $payload, string $orderId): void
    {
        $keys = array_values(array_filter([
            $this->stringOrNull(data_get($payload, 'checkout_id')),
            $this->stringOrNull(data_get($payload, 'checkout_token')),
        ]));

        if ($keys === []) {
            return;
        }

        $shop->checkouts()
            ->whereIn('checkout_id', $keys)
            ->where('status', 'open')
            ->update([
                'status' => 'recovered',
                'recovered_at' => now(),
                'recovered_order_id' => $orderId,
            ]);
    }

    /** Skip an out-of-order delivery: an incoming payload no newer than stored. */
    private function isStale(?Carbon $stored, ?Carbon $incoming): bool
    {
        return $stored !== null && $incoming !== null && $incoming->lessThanOrEqualTo($stored);
    }

    /** @param  array<string, mixed>  $payload */
    private function pickName(array $payload): ?string
    {
        foreach (['customer', 'shipping_address', 'billing_address'] as $source) {
            $first = trim((string) data_get($payload, "{$source}.first_name", ''));
            $last = trim((string) data_get($payload, "{$source}.last_name", ''));
            $name = trim("{$first} {$last}");
            if ($name !== '') {
                return $name;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $payload */
    private function pickPhone(array $payload): ?string
    {
        foreach (['phone', 'customer.phone', 'shipping_address.phone', 'billing_address.phone'] as $path) {
            $value = trim((string) data_get($payload, $path, ''));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array{title: string, quantity: int}>
     */
    private function pickLineItems(array $payload): array
    {
        $items = data_get($payload, 'line_items', []);
        if (! is_array($items)) {
            return [];
        }

        return array_values(array_map(fn ($item): array => [
            'title' => (string) (data_get($item, 'title') ?? 'Item'),
            'quantity' => (int) (data_get($item, 'quantity') ?? 1),
        ], $items));
    }

    /** @param  array<string, mixed>  $payload */
    private function orderNumber(array $payload): ?string
    {
        $name = data_get($payload, 'name');
        if (filled($name)) {
            return (string) $name;
        }

        $number = data_get($payload, 'order_number');

        return filled($number) ? '#'.$number : null;
    }

    /** @param  array<string, mixed>  $payload */
    private function isCod(array $payload): bool
    {
        $gateways = data_get($payload, 'payment_gateway_names', []);
        $gateways = is_array($gateways) ? $gateways : [];
        $gateways[] = data_get($payload, 'gateway');

        foreach ($gateways as $gateway) {
            if (preg_match('/cash on delivery|\bcod\b/i', (string) $gateway)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $payload */
    private function customerId(array $payload): ?string
    {
        return $this->stringOrNull(data_get($payload, 'customer.id'));
    }

    private function normalizeWaId(Shop $shop, ?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        try {
            return $this->phoneNumber->normalize($shop, $phone);
        } catch (CountryCodeRequired|InvalidPhoneNumber) {
            return null; // messy/absent Shopify phones must never fail the webhook
        }
    }

    private function date(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function stringOrNull(mixed $value): ?string
    {
        return filled($value) ? (string) $value : null;
    }
}
