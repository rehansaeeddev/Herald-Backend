<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Lang;

/**
 * One WhatsApp Cloud API connection per shop.
 *
 * Class name is single-capital "Whatsapp" on purpose: Laravel snake-cases
 * "WhatsAppConnection" to "whats_app_connections", which wouldn't match the
 * table. "WhatsappConnection" resolves to "whatsapp_connections".
 */
class WhatsappConnection extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->whatsappConnection(). */
    protected $fillable = [
        'status',
        'connected_via',
        'phone_number_id',
        'waba_id',
        'phone_number',
        'display_name',
        'business_category',
        'timezone',
        'business_description',
        'ai_knowledge',
        'ai_mode',
        'ai_away',
        'ai_business_hours',
        'ai_confidence',
        'ai_holding_enabled',
        'ai_holding_message',
        'ai_greeting',
        'ai_daily_cap',
        'ai_per_conversation_cap',
        'ai_kill',
        'access_token',
        'token_expires_at',
        'last_health_checked_at',
        'require_opt_in',
        'allow_utility',
        'allow_marketing',
        'default_language',
        'quiet_hours',
        'send_expiry_hours',
        'status_reason',
        'registration_pin',
        'registration_pin_number_id',
        'test_numbers',
    ];

    protected $hidden = [
        'access_token',
        'registration_pin',
        // Internal bookkeeping (which number the PIN was minted for); never
        // needed by the client.
        'registration_pin_number_id',
    ];

    /** Expose whether a token exists (never the token) and a ready-to-show reason. */
    protected $appends = ['has_token', 'status_message'];

    protected function casts(): array
    {
        return [
            // Encrypted at rest with APP_KEY, decrypted transparently in code.
            'access_token' => 'encrypted',
            'registration_pin' => 'encrypted',
            'token_expires_at' => 'datetime',
            'last_health_checked_at' => 'datetime',
            'require_opt_in' => 'boolean',
            'allow_utility' => 'boolean',
            'allow_marketing' => 'boolean',
            'send_expiry_hours' => 'integer',
            'test_numbers' => 'array',
            'ai_away' => 'boolean',
            'ai_business_hours' => 'array',
            'ai_holding_enabled' => 'boolean',
            'ai_daily_cap' => 'integer',
            'ai_per_conversation_cap' => 'integer',
            'ai_kill' => 'boolean',
        ];
    }

    protected function hasToken(): Attribute
    {
        return Attribute::make(get: fn (): bool => filled($this->access_token));
    }

    /**
     * The merchant-facing reason for the current status. status_reason holds an
     * errors.php code (e.g. "connection.pin_incorrect"); resolve it to the plain
     * message so the client never sees a raw Meta error. Text that isn't a known
     * code (a hand-written reason) passes through unchanged.
     */
    protected function statusMessage(): Attribute
    {
        return Attribute::make(get: function (): ?string {
            $reason = $this->status_reason;
            if (blank($reason)) {
                return null;
            }

            $key = "errors.{$reason}";

            return Lang::has($key) ? __($key) : $reason;
        });
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
