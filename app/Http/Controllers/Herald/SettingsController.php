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
            'assistant' => $this->assistant($connection),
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
            'assistant' => $this->saveAssistant($request, $connection),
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

    /** AI assistant settings (item 42 stage 2). */
    private function assistant(?WhatsappConnection $c): array
    {
        return [
            'mode' => $c?->ai_mode ?? 'off',
            'away' => $c === null ? false : (bool) $c->ai_away,
            'confidence' => $c?->ai_confidence ?? 'balanced',
            'business_hours' => $c?->ai_business_hours,
            'holding_enabled' => $c === null ? false : (bool) $c->ai_holding_enabled,
            'holding_message' => $c?->ai_holding_message,
            'greeting' => $c?->ai_greeting,
            'knowledge' => $c?->ai_knowledge,
            'daily_cap' => $c?->ai_daily_cap ?? 200,
            'per_conversation_cap' => $c?->ai_per_conversation_cap ?? 3,
            'kill' => $c === null ? false : (bool) $c->ai_kill,
        ];
    }

    private function saveAssistant(Request $request, WhatsappConnection $connection): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['sometimes', 'in:off,suggest,auto'],
            'away' => ['sometimes', 'boolean'],
            'confidence' => ['sometimes', 'in:cautious,balanced,confident'],
            'business_hours' => ['sometimes', 'nullable', 'array'],
            'business_hours.*.open' => ['required_with:business_hours.*.close', 'date_format:H:i'],
            'business_hours.*.close' => ['required_with:business_hours.*.open', 'date_format:H:i'],
            'holding_enabled' => ['sometimes', 'boolean'],
            'holding_message' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'greeting' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'knowledge' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'daily_cap' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'per_conversation_cap' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'kill' => ['sometimes', 'boolean'],
        ], [
            'mode.in' => __('errors.invalid_ai_mode'),
            'confidence.in' => __('errors.invalid_ai_confidence'),
            'business_hours.*.open.date_format' => __('errors.invalid_business_hours'),
            'business_hours.*.close.date_format' => __('errors.invalid_business_hours'),
        ]);

        $update = [];
        foreach ([
            'mode' => 'ai_mode', 'away' => 'ai_away', 'confidence' => 'ai_confidence',
            'holding_enabled' => 'ai_holding_enabled', 'daily_cap' => 'ai_daily_cap',
            'per_conversation_cap' => 'ai_per_conversation_cap', 'kill' => 'ai_kill',
        ] as $in => $col) {
            if (array_key_exists($in, $data)) {
                $update[$col] = $data[$in];
            }
        }

        // Nullable text fields — an empty string clears to null.
        foreach (['holding_message' => 'ai_holding_message', 'greeting' => 'ai_greeting', 'knowledge' => 'ai_knowledge'] as $in => $col) {
            if (array_key_exists($in, $data)) {
                $update[$col] = ($data[$in] ?? '') === '' ? null : $data[$in];
            }
        }

        if (array_key_exists('business_hours', $data)) {
            $update['ai_business_hours'] = $this->cleanBusinessHours($data['business_hours']);
        }

        if ($update !== []) {
            $connection->update($update);
        }

        return response()->json(['assistant' => $this->assistant($connection)]);
    }

    /**
     * Keep only known weekdays, each with both open + close, so junk keys can't
     * be stored. Empty → null (no schedule = always "away").
     *
     * @param  array<string, mixed>|null  $hours
     * @return array<string, array{open: string, close: string}>|null
     */
    private function cleanBusinessHours(?array $hours): ?array
    {
        $clean = [];
        foreach (['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as $day) {
            if (isset($hours[$day]['open'], $hours[$day]['close'])) {
                $clean[$day] = ['open' => $hours[$day]['open'], 'close' => $hours[$day]['close']];
            }
        }

        return $clean === [] ? null : $clean;
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
