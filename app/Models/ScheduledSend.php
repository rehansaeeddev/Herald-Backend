<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One pending outbound message in the automation/campaign send queue. A worker
 * claims due rows and sends them; the dedupe_key unique prevents double-enqueue,
 * and is_marketing lets an opt-out cancel only marketing sends.
 */
class ScheduledSend extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->scheduledSends(). */
    protected $fillable = [
        'kind',
        'is_marketing',
        'automation_id',
        'campaign_id',
        'contact_id',
        'message_id',
        'wa_id',
        'contact_name',
        'phone',
        'template_name',
        'language',
        'variables',
        'run_at',
        'status',
        'attempts',
        'claimed_at',
        'last_error',
        'dedupe_key',
    ];

    protected function casts(): array
    {
        return [
            'is_marketing' => 'boolean',
            'variables' => 'array',
            'attempts' => 'integer',
            'run_at' => 'datetime',
            'claimed_at' => 'datetime',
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

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }
}
