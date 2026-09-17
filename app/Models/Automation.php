<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Automation extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->automations(). */
    protected $fillable = [
        'name',
        'category',
        'trigger',
        'status',
        'config',
        'sends_count',
        'revenue_cents',
        'last_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'sends_count' => 'integer',
            'revenue_cents' => 'integer',
            'last_sent_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AutomationStep::class)->orderBy('position');
    }
}
