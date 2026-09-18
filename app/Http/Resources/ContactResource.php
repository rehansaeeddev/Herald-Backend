<?php

namespace App\Http\Resources;

use App\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Contact
 */
class ContactResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'wa_id' => $this->wa_id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'consent_status' => $this->consent_status,
            'opt_in' => $this->opt_in,
            'opt_in_source' => $this->opt_in_source,
            'opt_in_at' => $this->opt_in_at?->toIso8601String(),
            'shopify_customer_id' => $this->shopify_customer_id,
            'orders_count' => $this->orders_count,
            'total_spend_cents' => $this->total_spend_cents,
            'tags' => $this->tags ?? [],
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            // "Customer since" in the Inbox context panel — when Herald first saw them.
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
