<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    use HasFactory;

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
    ];

    protected function casts(): array
    {
        return [
            'unread' => 'boolean',
            'tags' => 'array',
            'last_message_at' => 'datetime',
            'window_expires_at' => 'datetime',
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
