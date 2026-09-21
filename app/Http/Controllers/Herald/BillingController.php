<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\Shopify\Billing;
use App\Services\Shopify\Exceptions\ShopifyApiException;
use App\Services\Shopify\Exceptions\ShopifyReauthRequired;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Billing (item 49) — Shopify Billing API. Plans come from config/herald.php
 * (empty until pricing is set → the page shows an honest "not available" state).
 * See docs/designs/billing.md.
 */
class BillingController extends Controller
{
    public function __construct(private readonly Billing $billing) {}

    /** GET /api/herald/billing — plans, the shop's current subscription, usage. */
    public function show(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        // Self-heal a just-approved subscription: the return redirect carries no
        // session token, so we re-check the live status once here (the webhook is
        // the durable path; this covers the gap before it arrives).
        if ($shop->billing_status === 'pending' && $shop->subscription_id) {
            try {
                $status = $this->billing->subscriptionStatus($shop, $shop->subscription_id);
                if ($status !== null) {
                    $this->applyStatus($shop, $status);
                }
            } catch (ShopifyApiException|ShopifyReauthRequired) {
                // Leave it pending; the webhook or a later load will resolve it.
            }
        }

        return response()->json([
            'plans' => array_values(config('herald.billing.plans', [])),
            'current' => ['plan' => $shop->plan, 'status' => $shop->billing_status],
            'usage' => ['conversations_this_month' => $this->conversationsThisMonth($shop)],
            'test' => (bool) config('herald.billing.test'),
        ]);
    }

    /** POST /api/herald/billing/subscribe — start a subscription for a plan. */
    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['plan' => ['required', 'string']]);
        $shop = $this->shop($request);

        $plan = collect(config('herald.billing.plans', []))->firstWhere('key', $data['plan']);
        if ($plan === null) {
            return response()->json(['code' => 'plan_unavailable', 'message' => __('errors.plan_unavailable')], 422);
        }

        try {
            $result = $this->billing->createSubscription($shop, $plan);
        } catch (ShopifyReauthRequired) {
            return response()->json(['code' => 'reauth_required', 'message' => __('errors.reauth_required')], 409);
        } catch (ShopifyApiException) {
            return response()->json(['code' => 'billing_failed', 'message' => __('errors.billing_failed')], 502);
        }

        $shop->update([
            'plan' => $plan['key'],       // tentative — confirmed once it goes active
            'billing_status' => 'pending',
            'subscription_id' => $result['id'],
        ]);

        return response()->json(['confirmation_url' => $result['confirmation_url']]);
    }

    /** Persist a Shopify status; anything but active/pending leaves no live plan. */
    private function applyStatus(Shop $shop, string $status): void
    {
        $shop->billing_status = $status;
        if (! in_array($status, ['active', 'pending'], true)) {
            $shop->plan = null;
        }
        $shop->save();
    }

    private function conversationsThisMonth(Shop $shop): int
    {
        $since = Carbon::now($shop->timezone ?: 'UTC')->startOfMonth()->utc();

        return $shop->conversations()->where('created_at', '>=', $since)->count();
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
