<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contact extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->contacts(). */
    protected $fillable = [
        'wa_id',
        'name',
        'phone',
        'email',
        'consent_status',
        'opt_in_source',
        'opt_in_at',
        'shopify_customer_id',
        'orders_count',
        'total_spend_cents',
        'tags',
        'last_message_at',
    ];

    /** opt_in is derived from consent_status, never stored; surface it in JSON. */
    protected $appends = ['opt_in'];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'orders_count' => 'integer',
            'total_spend_cents' => 'integer',
            'opt_in_at' => 'datetime',
            'last_message_at' => 'datetime',
        ];
    }

    /** Computed boolean; the stored source of truth is consent_status. */
    protected function optIn(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->consent_status === 'subscribed',
        );
    }

    /** Contacts who have opted in to messaging. */
    public function scopeSubscribed(Builder $query): Builder
    {
        return $query->where('consent_status', 'subscribed');
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }
}
