<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Services\Ai\ChatClient;
use Illuminate\Http\JsonResponse;

class AiController extends Controller
{
    /**
     * Whether the AI is switched on for this deployment. Read-only, no secrets:
     * the frontend uses it to show or hide AI affordances (e.g. the Inbox
     * "Suggest a reply" button). The API key is never exposed here.
     */
    public function status(ChatClient $ai): JsonResponse
    {
        $enabled = $ai->configured();

        return response()->json([
            'enabled' => $enabled,
            'model' => $enabled ? $ai->model() : null,
        ]);
    }
}
