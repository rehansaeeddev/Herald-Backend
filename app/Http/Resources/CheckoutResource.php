<?php

namespace App\Http\Resources;

use App\Models\Checkout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One abandoned checkout, as the Carts page's "Abandoned checkouts" tab renders
 * it. Raw fields only — the client formats the item summary and the "Guest
 * shopper" display fallback (see pages/carts/format.ts). `contacted` is the
 * derived flag the WhatsApp badge reads; recovered_order_id is deliberately not
 * exposed (dead — never rendered).
 *
 * @mixin Checkout
 */
class CheckoutResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_name' => $this->customer_name,
            'phone' => $this->phone,
            'wa_id' => $this->wa_id,
            // [{title, quantity}] — the client builds the "Title × 2, …" summary.
            'line_items' => $this->line_items ?? [],
            'total_cents' => (int) $this->total_cents,
            'currency' => $this->currency,
            'abandoned_at' => $this->abandoned_at?->toIso8601String(),
            // The WhatsApp column shows "Reminder sent" once we've contacted them.
            'contacted' => $this->contacted_at !== null,
            'status' => $this->status,
        ];
    }
}
