<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Services\WhatsApp\CustomerLookup;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Fills a contact's details from Shopify (name, customer id, order count) by
 * matching its wa_id to a customer's phone. Best-effort — dispatched when a new
 * contact appears from an inbound message.
 */
class EnrichContact implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly int $contactId) {}

    public function handle(CustomerLookup $lookup): void
    {
        $contact = Contact::with('shop')->find($this->contactId);
        if ($contact === null || $contact->shop === null) {
            return;
        }

        $match = $lookup->matchByPhone($contact->shop, (string) $contact->wa_id);
        if ($match === null) {
            return;
        }

        $contact->fill(array_filter([
            'name' => $match['name'] !== '' ? $match['name'] : null,
            'shopify_customer_id' => $match['id'],
            'orders_count' => $match['orders_count'],
        ], fn ($value) => $value !== null))->save();
    }
}
