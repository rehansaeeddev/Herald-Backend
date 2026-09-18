<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    /** The shop the current session token belongs to. */
    public function show(Request $request): JsonResponse
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        return response()->json([
            'shop' => [
                'domain' => $shop->domain,
                'name' => $shop->name,
                'currency' => $shop->currency,
                'scopes' => $shop->scopes,
                'installed_at' => $shop->installed_at?->toIso8601String(),
            ],
        ]);
    }
}
