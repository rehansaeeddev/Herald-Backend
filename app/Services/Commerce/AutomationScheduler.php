<?php

namespace App\Services\Commerce;

use App\Models\Automation;
use App\Models\Order;
use App\Models\Shop;

/**
 * Enqueues automation sends off an order's lifecycle (item 31). Sibling to
 * RecoveryScheduler, which owns the cart_abandoned trigger off the checkout
 * ingest; this one owns the order-based triggers off the order ingest.
 *
 * It only ever writes scheduled_sends rows — the worker (item 34) does the
 * actual sending. Every enqueue is idempotent via a per-shop unique dedupe_key,
 * so a retried orders/* webhook never queues a message twice.
 */
class AutomationScheduler
{
    /**
     * Enqueue sends for the triggers this order just satisfied.
     *
     * @param  bool  $wasNew  the order row was created by this webhook (order_placed)
     * @param  ?string  $previousFulfillment  fulfillment_status before this webhook (order_fulfilled)
     * @return int number of NEW sends enqueued
     */
    public function fireOrderTriggers(Shop $shop, Order $order, bool $wasNew, ?string $previousFulfillment): int
    {
        if (blank($order->wa_id)) {
            return 0; // nothing to message
        }

        $triggers = [];
        if ($wasNew) {
            $triggers[] = 'order_placed';
        }
        if ($this->becameFulfilled($previousFulfillment, $order->fulfillment_status)) {
            $triggers[] = 'order_fulfilled';
        }

        if ($triggers === []) {
            return 0;
        }

        $automations = $shop->automations()
            ->where('status', 'active')
            ->whereIn('trigger', $triggers)
            ->with('steps')
            ->get();

        $enqueued = 0;
        foreach ($automations as $automation) {
            $enqueued += $this->enqueue($shop, $automation, $order);
        }

        return $enqueued;
    }

    /**
     * Cancel an order's still-pending automation sends (the order was cancelled).
     *
     * @return int number of sends cancelled
     */
    public function cancelForOrder(Shop $shop, string $orderId): int
    {
        if ($orderId === '') {
            return 0;
        }

        return $shop->scheduledSends()
            ->where('status', 'pending')
            ->whereRaw("dedupe_key LIKE ? ESCAPE '\\'", [$this->escapeLike("order:{$orderId}:auto:").'%'])
            ->update(['status' => 'cancelled']);
    }

    /** Enqueue one automation's steps for an order. */
    private function enqueue(Shop $shop, Automation $automation, Order $order): int
    {
        $steps = $automation->sendableSteps();
        if ($steps === []) {
            return 0; // nothing configured to send
        }

        // Category drives marketing: a transactional automation survives an
        // opt-out; anything else is marketing and needs a subscribed contact.
        $isMarketing = $automation->category !== 'transactional';
        $contact = $shop->contacts()->where('wa_id', $order->wa_id)->first();

        if ($isMarketing && ($contact === null || $contact->consent_status !== 'subscribed')) {
            return 0; // never send marketing to a non-subscriber
        }

        $language = $automation->sendLanguage();
        $cumulative = 0;
        $enqueued = 0;

        foreach ($steps as $step) {
            $cumulative += $step['delay_minutes']; // delay is measured from the previous step
            $runAt = now()->addMinutes($cumulative);

            $send = $shop->scheduledSends()->firstOrCreate(
                ['dedupe_key' => "order:{$order->order_id}:auto:{$automation->id}:{$step['position']}"],
                [
                    'kind' => 'automation_send',
                    'is_marketing' => $isMarketing,
                    'automation_id' => $automation->id,
                    'contact_id' => $contact?->id,
                    'wa_id' => $order->wa_id,
                    'contact_name' => $order->customer_name,
                    'phone' => $order->phone,
                    'template_name' => $step['template_name'],
                    'language' => $language,
                    'variables' => [],
                    'run_at' => $runAt,
                    'expires_at' => $runAt->copy()->addHours((int) config('whatsapp.send_ttl_hours', 24)),
                    'status' => 'pending',
                ],
            );

            if ($send->wasRecentlyCreated) {
                $enqueued++;
            }
        }

        return $enqueued;
    }

    /** A fulfillment transition INTO 'fulfilled' (not merely staying fulfilled). */
    private function becameFulfilled(?string $previous, ?string $current): bool
    {
        return $current === 'fulfilled' && $previous !== 'fulfilled';
    }

    /** Escapes LIKE wildcards so an order id's %, _ or \ is matched literally. */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
