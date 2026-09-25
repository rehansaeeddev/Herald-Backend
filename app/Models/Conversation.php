<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    use HasFactory;

    /** Whether the 24-hour free-form reply window is currently open. */
    public function windowOpen(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->window_expires_at !== null && $this->window_expires_at->isFuture(),
        );
    }

    /** shop_id is intentionally excluded — create via $shop->conversations(). */
    protected $fillable = [
        'contact_id',
        'status',
        'assigned_to_id',
        'unread',
        'last_message_preview',
        'last_message_at',
        'window_expires_at',
        'tags',
        'ai_handoff_at',
        'ai_paused',
        'last_bot_reply_at',
    ];

    protected function casts(): array
    {
        return [
            'unread' => 'boolean',
            'tags' => 'array',
            'last_message_at' => 'datetime',
            'window_expires_at' => 'datetime',
            'ai_handoff_at' => 'datetime',
            'ai_paused' => 'boolean',
            'last_bot_reply_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
