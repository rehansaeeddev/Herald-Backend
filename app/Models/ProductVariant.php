<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductVariant extends Model
{
    use HasFactory;

    /** shop_id is set from the parent product during sync; product_id is the local FK. */
    protected $fillable = [
        'product_id',
        'variant_id',
        'inventory_item_id',
        'title',
        'sku',
        'price_cents',
        'compare_at_price_cents',
        'currency',
        'inventory_quantity',
        'inventory_policy',
        'available',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'compare_at_price_cents' => 'integer',
            'inventory_quantity' => 'integer',
            'position' => 'integer',
            'available' => 'boolean',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
