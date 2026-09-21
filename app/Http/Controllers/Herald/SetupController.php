<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Setup wizard status (item 37) — the three onboarding signals, each REAL (the
 * original faked two of the three checkmarks in client state):
 *   - connected        ← whatsapp_connections.status
 *   - automations_active ← count of active automations (step 2 is done at > 0)
 *   - test_sent         ← an activity_events row meta->type=connection_test_send,
 *                         written by /whatsapp/test-message (so it survives reload)
 *
 * "Skip for now" persists shops.setup_dismissed_at; the Dashboard's onboarding
 * nudge and the wizard both read this so a skipped merchant isn't re-nagged.
 */
class SetupController extends Controller
{
    /** GET /api/herald/setup/status. */
    public function status(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        return response()->json([
            'connected' => $shop->whatsappConnection?->status === 'connected',
            'automations_active' => $shop->automations()->where('status', 'active')->count(),
            'test_sent' => $shop->activityEvents()->where('meta->type', 'connection_test_send')->exists(),
            'dismissed_at' => $shop->setup_dismissed_at?->toIso8601String(),
        ]);
    }

    /** POST /api/herald/setup/dismiss — remember "Skip for now" (idempotent). */
    public function dismiss(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        if ($shop->setup_dismissed_at === null) {
            $shop->forceFill(['setup_dismissed_at' => now()])->save();
        }

        return response()->json(['dismissed_at' => $shop->setup_dismissed_at?->toIso8601String()]);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
