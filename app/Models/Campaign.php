<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Campaign extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->campaigns(). */
    protected $fillable = [
        'name',
        'status',
        'segment_id',
        'template_name',
        'template_language',
        'template_variables',
        'variable_fallback',
        'scheduled_at',
        'sent_at',
        'sent_count',
        'delivered_count',
        'replied_count',
        'revenue_cents',
    ];

    protected function casts(): array
    {
        return [
            'template_variables' => 'array',
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'sent_count' => 'integer',
            'delivered_count' => 'integer',
            'replied_count' => 'integer',
            'revenue_cents' => 'integer',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class);
    }
}
