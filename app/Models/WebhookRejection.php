<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Shopify webhook that failed the HMAC check for a known installed shop.
 * Append-only: there is no updated_at. Written (throttled) by
 * VerifyShopifyWebhook, read by the dashboard health card, pruned after 48h.
 */
class WebhookRejection extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'shop_id',
        'topic',
    ];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
