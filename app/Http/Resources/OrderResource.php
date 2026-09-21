<?php

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One order, as the Carts page's "Orders" and "Cash on delivery" tabs render it.
 * `wa_id` is exposed so the client can enable the COD-confirmation button only
 * when there's a usable WhatsApp number (the send fails otherwise). No line
 * items — the orders tables don't show a cart column.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'customer_name' => $this->customer_name,
            'phone' => $this->phone,
            'wa_id' => $this->wa_id,
            'total_cents' => (int) $this->total_cents,
            'currency' => $this->currency,
            'financial_status' => $this->financial_status,
            'fulfillment_status' => $this->fulfillment_status,
            'is_cod' => (bool) $this->is_cod,
            'cod_status' => $this->cod_status,
            'processed_at' => $this->processed_at?->toIso8601String(),
        ];
    }
}
