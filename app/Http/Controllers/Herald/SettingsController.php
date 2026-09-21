<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings — the shop's messaging policy (item 51). Every setting here is an
 * existing whatsapp_connections column with a named backend reader:
 *   - allow_utility / allow_marketing / require_opt_in → Inbox::assertTemplateAllowed
 *   - quiet_hours → SendQueue::quietHoursResume (postpones due sends)
 *
 * The physical WhatsApp connection (number, token, test recipients) stays on the
 * Connection page; this page never touches it. See docs/designs/settings.md.
 */
class SettingsController extends Controller
{
    /** Column defaults — mirrored so the page renders before a connection exists. */
    private const DEFAULTS = [
        'allow_utility' => true,
        'allow_marketing' => true,
        'require_opt_in' => true,
        'quiet_hours' => null,
    ];

    /** GET /api/herald/settings — the current messaging policy. */
    public function show(Request $request): JsonResponse
    {
        $connection = $this->shop($request)->whatsappConnection;

        return response()->json([
            'connected' => $connection?->status === 'connected',
            'messaging' => $this->messaging($connection),
        ]);
    }

    /** PUT /api/herald/settings — save the messaging policy. */
    public function update(Request $request): JsonResponse
    {
        $connection = $this->shop($request)->whatsappConnection;

        // The policy lives on the connection, so there must be one to set it on.
        if ($connection === null) {
            return response()->json(['code' => 'not_connected', 'message' => __('errors.not_connected')], 409);
        }

        $data = $request->validate([
            'allow_utility' => ['required', 'boolean'],
            'allow_marketing' => ['required', 'boolean'],
            'require_opt_in' => ['required', 'boolean'],
            // Empty string clears it; otherwise a 24-hour HH:MM-HH:MM window.
            'quiet_hours' => ['nullable', 'string', 'regex:/^$|^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/'],
        ], [
            'quiet_hours.regex' => __('errors.invalid_quiet_hours'),
        ]);

        $connection->update([
            'allow_utility' => $data['allow_utility'],
            'allow_marketing' => $data['allow_marketing'],
            'require_opt_in' => $data['require_opt_in'],
            // Normalise "" → null so "no quiet hours" is one representation.
            'quiet_hours' => ($data['quiet_hours'] ?? '') === '' ? null : $data['quiet_hours'],
        ]);

        return response()->json([
            'connected' => $connection->status === 'connected',
            'messaging' => $this->messaging($connection),
        ]);
    }

    /**
     * @return array{allow_utility: bool, allow_marketing: bool, require_opt_in: bool, quiet_hours: string|null}
     */
    private function messaging(?WhatsappConnection $connection): array
    {
        if ($connection === null) {
            return self::DEFAULTS;
        }

        return [
            'allow_utility' => (bool) $connection->allow_utility,
            'allow_marketing' => (bool) $connection->allow_marketing,
            'require_opt_in' => (bool) $connection->require_opt_in,
            'quiet_hours' => $connection->quiet_hours,
        ];
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
