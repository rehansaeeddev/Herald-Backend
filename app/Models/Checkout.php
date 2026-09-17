<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Checkout extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->checkouts(). */
    protected $fillable = [
        'checkout_id',
        'shopify_customer_id',
        'customer_name',
        'phone',
        'wa_id',
        'email',
        'line_items',
        'total_cents',
        'currency',
        'abandoned_at',
        'shopify_updated_at',
        'status',
        'contacted_at',
        'recovered_at',
        'recovered_order_id',
    ];

    protected function casts(): array
    {
        return [
            'line_items' => 'array',
            'total_cents' => 'integer',
            'abandoned_at' => 'datetime',
            'shopify_updated_at' => 'datetime',
            'contacted_at' => 'datetime',
            'recovered_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
