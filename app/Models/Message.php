<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->messages() / a conversation. */
    protected $fillable = [
        'conversation_id',
        'client_message_id',
        'wa_message_id',
        'direction',
        'from_bot',
        'type',
        'body',
        'template_name',
        'media_id',
        'media_type',
        'media_mime',
        'media_status',
        'is_voice',
        'media_filename',
        'reaction_emoji',
        'payload',
        'status',
        'error_reason',
        'sent_by_user_id',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'from_bot' => 'boolean',
            'is_voice' => 'boolean',
            'payload' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
