<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'access_token',
        'token_expires_at',
        'require_opt_in',
        'allow_utility',
        'allow_marketing',
        'default_language',
        'quiet_hours',
    ];

    protected $hidden = [
        'access_token',
    ];

    protected function casts(): array
    {
        return [
            // Encrypted at rest with APP_KEY, decrypted transparently in code.
            'access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'require_opt_in' => 'boolean',
            'allow_utility' => 'boolean',
            'allow_marketing' => 'boolean',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
