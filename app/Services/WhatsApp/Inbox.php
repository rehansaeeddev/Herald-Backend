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
            $pattern = '%'.$this->escapeLike((string) $filters['search']).'%';
            $query->whereHas('contact', function ($contact) use ($pattern) {
                $contact->where(function ($q) use ($pattern) {
                    $q->whereRaw("name LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("wa_id LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("phone LIKE ? ESCAPE '\\'", [$pattern]);
                });
            });
        }

        return $query->cursorPaginate($perPage);
    }

    /** Escapes LIKE wildcards so a user's %, _ or \ is matched literally. */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /** A thread's messages, newest first (the client loads older via the cursor). */
    public function thread(Conversation $conversation, int $perPage = 50): CursorPaginator
    {
        return $conversation->messages()
            ->orderByDesc('id')
            ->cursorPaginate($perPage);
    }
}
