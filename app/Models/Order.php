<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->orders(). */
    protected $fillable = [
        'order_id',
        'order_number',
        'shopify_customer_id',
        'customer_name',
        'phone',
        'wa_id',
        'email',
        'line_items',
        'total_cents',
        'currency',
        'financial_status',
        'fulfillment_status',
        'is_cod',
        'cod_status',
        'checkout_id',
        'processed_at',
        'shopify_updated_at',
    ];

    protected function casts(): array
    {
        return [
            'line_items' => 'array',
            'total_cents' => 'integer',
            'is_cod' => 'boolean',
            'processed_at' => 'datetime',
            'shopify_updated_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
