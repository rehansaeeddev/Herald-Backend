<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings (item 51) — the shop's settings hub, grouped by category. Every
 * editable field is an existing whatsapp_connections column with a named backend
 * reader (Inbox consent gate, SendQueue quiet-hours / expiry). The physical
 * WhatsApp connection stays on the Connection page. See docs/designs/settings.md.
 *
 * Read is one grouped GET; each editable category has its own PATCH (partial
 * bodies — only the changed fields are sent). General / WhatsApp / billing / data
 * / resources are read-only or navigational and carry no PATCH.
 */
class SettingsController extends Controller
{
    /** GET /api/herald/settings — every category's current values. */
    public function show(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $connection = $shop->whatsappConnection;

        return response()->json([
            'connected' => $connection?->status === 'connected',
            'general' => [
                'store_name' => $shop->name,
                'domain' => $shop->domain,
                'currency' => $shop->currency,
                'timezone' => $shop->timezone,
            ],
            'whatsapp' => [
                'status' => $connection?->status,
                'phone_number' => $connection?->phone_number,
                'display_name' => $connection?->display_name,
            ],
            'sending' => $this->sending($connection),
            'consent' => $this->consent($connection),
        ]);
    }

    /** PATCH /api/herald/settings/{category} — save one editable category. */
    public function update(Request $request, string $category): JsonResponse
    {
        $connection = $this->shop($request)->whatsappConnection;

        if ($connection === null) {
            return response()->json(['code' => 'not_connected', 'message' => __('errors.not_connected')], 409);
        }

        return match ($category) {
            'sending' => $this->saveSending($request, $connection),
            'consent' => $this->saveConsent($request, $connection),
            default => response()->json(['code' => 'unknown_settings_category', 'message' => __('errors.unknown_settings_category')], 404),
        };
    }

    private function saveSending(Request $request, WhatsappConnection $connection): JsonResponse
    {
        $data = $request->validate([
            'allow_utility' => ['sometimes', 'boolean'],
            'allow_marketing' => ['sometimes', 'boolean'],
            // Empty string clears it; otherwise a 24-hour HH:MM-HH:MM window.
            'quiet_hours' => ['sometimes', 'nullable', 'string', 'regex:/^$|^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/'],
            'message_expiry_hours' => ['sometimes', 'integer', 'min:1', 'max:72'],
        ], [
            'quiet_hours.regex' => __('errors.invalid_quiet_hours'),
            'message_expiry_hours.integer' => __('errors.invalid_expiry'),
            'message_expiry_hours.min' => __('errors.invalid_expiry'),
            'message_expiry_hours.max' => __('errors.invalid_expiry'),
        ]);

        $update = [];
        if (array_key_exists('allow_utility', $data)) {
            $update['allow_utility'] = $data['allow_utility'];
        }
        if (array_key_exists('allow_marketing', $data)) {
            $update['allow_marketing'] = $data['allow_marketing'];
        }
        if (array_key_exists('quiet_hours', $data)) {
            $update['quiet_hours'] = ($data['quiet_hours'] ?? '') === '' ? null : $data['quiet_hours'];
        }
        if (array_key_exists('message_expiry_hours', $data)) {
            $update['send_expiry_hours'] = $data['message_expiry_hours'];
        }

        if ($update !== []) {
            $connection->update($update);
        }

        return response()->json(['sending' => $this->sending($connection)]);
    }

    private function saveConsent(Request $request, WhatsappConnection $connection): JsonResponse
    {
        $data = $request->validate(['require_opt_in' => ['sometimes', 'boolean']]);

        if (array_key_exists('require_opt_in', $data)) {
            $connection->update(['require_opt_in' => $data['require_opt_in']]);
        }

        return response()->json(['consent' => $this->consent($connection)]);
    }

    /**
     * @return array{allow_utility: bool, allow_marketing: bool, quiet_hours: string|null, message_expiry_hours: int}
     */
    private function sending(?WhatsappConnection $connection): array
    {
        return [
            'allow_utility' => $connection === null ? true : (bool) $connection->allow_utility,
            'allow_marketing' => $connection === null ? true : (bool) $connection->allow_marketing,
            'quiet_hours' => $connection?->quiet_hours,
            // Effective value so the field always shows a number (null → app default).
            'message_expiry_hours' => $connection?->send_expiry_hours ?? (int) config('whatsapp.send_ttl_hours', 24),
        ];
    }

    /**
     * @return array{require_opt_in: bool}
     */
    private function consent(?WhatsappConnection $connection): array
    {
        return ['require_opt_in' => $connection === null ? true : (bool) $connection->require_opt_in];
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
