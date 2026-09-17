<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Template extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->templates(). */
    protected $fillable = [
        'name',
        'category',
        'language',
        'status',
        'body',
        'footer',
        'buttons',
        'variables_example',
        'meta_template_id',
        'rejection_reason',
        'sends_count',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'buttons' => 'array',
            'variables_example' => 'array',
            'sends_count' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
