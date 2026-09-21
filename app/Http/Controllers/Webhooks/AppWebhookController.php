<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** App lifecycle webhooks (signature already checked by shopify.webhook). */
class AppWebhookController extends Controller
{
    /** app/uninstalled — the access token is already revoked on Shopify's side. */
    public function uninstalled(Request $request): Response
    {
        $this->shop($request)?->markUninstalled();

        return response()->noContent(200);
    }

    /** app/scopes_update — payload: { previous: string[], current: string[] } */
    public function scopesUpdate(Request $request): Response
    {
        $current = $request->input('current');
        $shop = $this->shop($request);

        if ($shop !== null && is_array($current)) {
            $shop->update([
                'scopes' => implode(',', array_filter($current, 'is_string')),
            ]);
        }

        return response()->noContent(200);
    }

    /**
     * app_subscriptions/update — keep the shop's billing status in step with
     * Shopify (activation, cancellation, decline, freeze). Only the shop's current
     * subscription is acted on; anything but active/pending leaves no live plan.
     */
    public function appSubscriptionUpdate(Request $request): Response
    {
        $shop = $this->shop($request);
        $subscription = $request->input('app_subscription', []);
        $id = $subscription['admin_graphql_api_id'] ?? null;
        $status = $subscription['status'] ?? null;

        if ($shop !== null && is_string($status) && $shop->subscription_id === $id) {
            $lower = strtolower($status);
            $shop->billing_status = $lower;
            if (! in_array($lower, ['active', 'pending'], true)) {
                $shop->plan = null;
            }
            $shop->save();
        }

        return response()->noContent(200);
    }

    private function shop(Request $request): ?Shop
    {
        return Shop::query()
            ->where('domain', $request->attributes->get('shop_domain'))
            ->first();
    }
}
