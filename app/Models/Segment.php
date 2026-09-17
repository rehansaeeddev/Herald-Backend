<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Segment extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->segments(). */
    protected $fillable = [
        'name',
        'criteria',
        'is_system',
        'cached_count',
    ];

    protected function casts(): array
    {
        return [
            'criteria' => 'array',
            'is_system' => 'boolean',
            'cached_count' => 'integer',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }
}
