<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Services\Shopify\CommerceIngest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Processes one Shopify checkout/order webhook off the request path (item 27) so
 * the endpoint returns 200 quickly. Resolves the shop and hands off to
 * CommerceIngest; an unknown shop is a no-op.
 */
class IngestCommerceWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  'checkout'|'order'  $kind
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $shopDomain,
        public readonly array $payload,
    ) {}

    public function handle(CommerceIngest $ingest): void
    {
        $shop = Shop::query()->where('domain', $this->shopDomain)->first();
        if ($shop === null) {
            return;
        }

        match ($this->kind) {
            'checkout' => $ingest->upsertCheckout($shop, $this->payload),
            'order' => $ingest->upsertOrder($shop, $this->payload),
            default => null,
        };
    }
}
