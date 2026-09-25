<?php

use App\Http\Controllers\Ai\AiController;
use App\Http\Controllers\Ai\SuggestReplyController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| AI service (/api/ai/*)
|--------------------------------------------------------------------------
|
| Herald's AI layer. Like /api/herald/*, every route is authenticated with
| the Shopify session token, so the current Shop is in
| $request->attributes->get('shop'). Kept as its own group so the AI service
| stays a distinct surface (and can grow — suggested replies, chatbot, etc.).
|
*/

Route::get('status', [AiController::class, 'status']);

// Draft a reply for a conversation (human-in-loop; nothing is sent).
Route::post('conversations/{conversation}/suggest-reply', [SuggestReplyController::class, 'store']);
