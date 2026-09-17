<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Shop;
use App\Services\WhatsApp\Inbox;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InboxController extends Controller
{
    public function __construct(private readonly Inbox $inbox) {}

    /** Conversation list — cursor-paginated, filtered, newest activity first. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:open,snoozed,closed'],
            'unread' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            'updated_after' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $conversations = $this->inbox->list(
            $this->shop($request),
            $filters,
            (int) ($filters['per_page'] ?? 30),
        );

        return ConversationResource::collection($conversations);
    }

    /** One thread: the conversation + its messages (paginated). 404 for another shop's id. */
    public function show(Request $request, string $conversation): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $shop = $this->shop($request);
        $model = $shop->conversations()->with('contact')->findOrFail($conversation);
        $perPage = (int) ($validated['per_page'] ?? 50);

        return MessageResource::collection($this->inbox->thread($model, $perPage))
            ->additional(['conversation' => new ConversationResource($model)]);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
