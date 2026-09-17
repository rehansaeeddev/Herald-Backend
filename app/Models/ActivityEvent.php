<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityEvent extends Model
{
    use HasFactory;

    /** Append-only audit log: rows are never updated, so there is no updated_at. */
    const UPDATED_AT = null;

    /** shop_id is intentionally excluded — create via $shop->activityEvents(). */
    protected $fillable = [
        'category',
        'tone',
        'text',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
