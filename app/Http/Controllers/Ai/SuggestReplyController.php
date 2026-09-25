<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\Ai\ReplySuggester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/ai/conversations/{conversation}/suggest-reply
 *
 * Returns an AI-drafted reply for the Inbox to show the agent. Human-in-loop:
 * nothing is sent — the agent reviews, edits, and sends it themselves. The
 * suggester never throws, so an unusable/unavailable AI simply comes back as a
 * handoff.
 */
class SuggestReplyController extends Controller
{
    public function __construct(private readonly ReplySuggester $suggester) {}

    public function store(Request $request, string $conversation): JsonResponse
    {
        $shop = $this->shop($request);
        // 404 for another shop's id — never leak across tenants.
        $model = $shop->conversations()->with('contact')->findOrFail($conversation);

        $suggestion = $this->suggester->suggest($model);

        return response()->json([
            'reply' => $suggestion->reply,
            'confidence' => $suggestion->confidence,
            'handoff' => $suggestion->handoff,
            'reason' => $suggestion->reason,
        ]);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
