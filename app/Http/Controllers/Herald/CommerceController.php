<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\CheckoutResource;
use App\Http\Resources\OrderResource;
use App\Jobs\BackfillCommerce;
use App\Models\Shop;
use App\Services\Commerce\CartMetrics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Carts & orders — the read side (item 36) plus the one-time backfill.
 *
 * The three lists are cursor-paginated (newest first), each ordered on the
 * timestamp that means "when this happened" with the id as a stable tiebreaker.
 * The tab counts and the four headline numbers come from CartMetrics, not from
 * these lists — the same list/stats split the rest of the app uses.
 */
class CommerceController extends Controller
{
    public function __construct(private readonly CartMetrics $metrics) {}

    /**
     * GET /api/herald/commerce/checkouts?status=open&cursor=&per_page=
     *
     * Abandoned checkouts (the default, status=open). `status` also accepts
     * `recovered`; anything else is a 422.
     */
    public function checkouts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['open', 'recovered'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $checkouts = $this->shop($request)->checkouts()
            ->where('status', $data['status'] ?? 'open')
            ->orderByDesc('abandoned_at')
            ->orderByDesc('id')
            ->cursorPaginate($data['per_page'] ?? 25);

        return CheckoutResource::collection($checkouts)->response();
    }

    /**
     * GET /api/herald/commerce/orders?cod=1&cursor=&per_page=
     *
     * All orders, or (cod=1) only cash-on-delivery orders, newest processed first.
     */
    public function orders(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cod' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $orders = $this->shop($request)->orders()
            ->when($request->boolean('cod'), fn ($query) => $query->where('is_cod', true))
            ->orderByDesc('processed_at')
            ->orderByDesc('id')
            ->cursorPaginate($data['per_page'] ?? 25);

        return OrderResource::collection($orders)->response();
    }

    /**
     * GET /api/herald/commerce/metrics — recovered revenue + recovery rate, COD
     * confirmation rate + waiting, missing-phone count, and the three tab counts.
     */
    public function metrics(Request $request): JsonResponse
    {
        return response()->json($this->metrics->forShop($this->shop($request)));
    }

    /**
     * POST /api/herald/commerce/backfill — queue a one-time import of the shop's
     * existing carts and orders from Shopify (item 28).
     */
    public function backfill(Request $request): JsonResponse
    {
        BackfillCommerce::dispatch($this->shop($request)->id);

        return response()->json(['status' => 'queued'], 202);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
