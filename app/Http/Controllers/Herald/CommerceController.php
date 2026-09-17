<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Jobs\BackfillCommerce;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommerceController extends Controller
{
    /**
     * POST /api/herald/commerce/backfill — queue a one-time import of the shop's
     * existing carts and orders from Shopify (item 28).
     */
    public function backfill(Request $request): JsonResponse
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        BackfillCommerce::dispatch($shop->id);

        return response()->json(['status' => 'queued'], 202);
    }
}
