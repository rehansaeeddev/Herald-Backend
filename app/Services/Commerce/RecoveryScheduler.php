<?php

namespace App\Services\Commerce;

use App\Models\Checkout;
use App\Models\Shop;

/**
 * Schedules and cancels abandoned-cart recovery sends (item 29). On abandon it
 * enqueues one ScheduledSend per active cart_abandoned automation; on recovery
 * (an order lands) it cancels those that haven't fired. The queue itself is
 * drained by the worker in item 34.
 */
class RecoveryScheduler
{
    /**
     * Enqueue recovery sends for a still-open checkout. Idempotent: a repeated
     * webhook keeps the original job (the dedupe_key stays unique per shop).
     *
     * @return int number of NEW sends enqueued
     */
    public function scheduleForCheckout(Shop $shop, Checkout $checkout): int
    {
        if ($checkout->status !== 'open' || blank($checkout->wa_id)) {
            return 0;
        }

        $automations = $shop->automations()
            ->where('status', 'active')
            ->where('trigger', 'cart_abandoned')
            ->get();

        $enqueued = 0;

        foreach ($automations as $automation) {
            $template = (string) data_get($automation->config, 'templateName', '');
            if ($template === '') {
                continue; // an automation with no template can't send
            }

            $delay = (int) data_get($automation->config, 'delayMinutes', 60);
            $language = (string) data_get($automation->config, 'language', 'en_US');
            $runAt = now()->addMinutes($delay);

            $send = $shop->scheduledSends()->firstOrCreate(
                ['dedupe_key' => "auto:{$checkout->checkout_id}:{$automation->id}"],
                [
                    'kind' => 'automation_send',
                    // Recovery nudges are marketing (an opt-out cancels them);
                    // a transactional automation survives an opt-out.
                    'is_marketing' => $automation->category !== 'transactional',
                    'automation_id' => $automation->id,
                    'wa_id' => $checkout->wa_id,
                    'contact_name' => $checkout->customer_name,
                    'phone' => $checkout->phone,
                    'template_name' => $template,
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

    /**
     * Cancel a checkout's still-pending recovery sends (the cart converted). The
     * order references the checkout by id or token, so pass both.
     *
     * @param  array<int, ?string>  $checkoutKeys
     * @return int number of sends cancelled
     */
    public function cancelForCheckout(Shop $shop, array $checkoutKeys): int
    {
        $keys = array_values(array_filter($checkoutKeys, fn ($k) => filled($k)));
        if ($keys === []) {
            return 0;
        }

        return $shop->scheduledSends()
            ->where('status', 'pending')
            ->where(function ($query) use ($keys) {
                foreach ($keys as $key) {
                    $query->orWhereRaw("dedupe_key LIKE ? ESCAPE '\\'", [$this->escapeLike("auto:{$key}:").'%']);
                }
            })
            ->update(['status' => 'cancelled']);
    }

    /** Escapes LIKE wildcards so a checkout token's %, _ or \ is matched literally. */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
