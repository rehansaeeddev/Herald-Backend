<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\Shop;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Carbon;

/**
 * Read side of the inbox: the conversation list and a thread's messages, both
 * cursor-paginated and scoped to one shop.
 */
class Inbox
{
    /**
     * @param  array<string, mixed>  $filters  status, unread, search, updated_after
     */
    public function list(Shop $shop, array $filters = [], int $perPage = 30): CursorPaginator
    {
        $query = $shop->conversations()
            ->with('contact')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (array_key_exists('unread', $filters) && $filters['unread'] !== null) {
            $query->where('unread', filter_var($filters['unread'], FILTER_VALIDATE_BOOLEAN));
        }

        if (! empty($filters['updated_after'])) {
            $query->where('updated_at', '>', Carbon::parse($filters['updated_after']));
        }

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->whereHas('contact', function ($contact) use ($search) {
                $contact->where('name', 'like', "%{$search}%")
                    ->orWhere('wa_id', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        return $query->cursorPaginate($perPage);
    }

    /** A thread's messages, newest first (the client loads older via the cursor). */
    public function thread(Conversation $conversation, int $perPage = 50): CursorPaginator
    {
        return $conversation->messages()
            ->orderByDesc('id')
            ->cursorPaginate($perPage);
    }
}
