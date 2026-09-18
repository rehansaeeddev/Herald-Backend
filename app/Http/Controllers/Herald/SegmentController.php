<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Http\Resources\SegmentResource;
use App\Models\Segment;
use App\Models\Shop;
use App\Services\Commerce\SegmentMembers;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Segments (item 32) — reusable, opted-in contact groups for campaigns. Membership
 * is always subscribed-only and is computed by SegmentMembers from the segment's
 * criteria ({min_orders?, min_spend_cents?, tag?}); empty criteria means "all
 * opted-in contacts". Member counts are recomputed live and cached on the row
 * wherever we surface one.
 */
class SegmentController extends Controller
{
    public function __construct(private readonly SegmentMembers $members) {}

    /** GET /api/herald/segments — this shop's segments, each with a fresh member count. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $shop = $this->shop($request);

        $segments = $shop->segments()->orderByDesc('created_at')->get();

        $segments->each(fn (Segment $segment) => $this->refreshCount($shop, $segment));

        return SegmentResource::collection($segments);
    }

    /** POST /api/herald/segments — create a segment (name required; criteria optional). */
    public function store(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $data = $this->validatePayload($request);

        $segment = $shop->segments()->create([
            'name' => $data['name'],
            'criteria' => $this->normalizeCriteria($data['criteria'] ?? [], $shop->currency),
            'is_system' => false,
        ]);

        $this->refreshCount($shop, $segment);

        return response()->json(new SegmentResource($segment), 201);
    }

    /** GET /api/herald/segments/{segment} — one segment with its current member count. */
    public function show(Request $request, string $segment): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->segments()->findOrFail($segment);

        $this->refreshCount($shop, $model);

        return response()->json(new SegmentResource($model));
    }

    /** GET /api/herald/segments/{segment}/members — the matching subscribed contacts, paginated. */
    public function members(Request $request, string $segment): AnonymousResourceCollection
    {
        $shop = $this->shop($request);
        $model = $shop->segments()->findOrFail($segment);

        $contacts = $this->members->query($shop, $model)
            ->orderByDesc('total_spend_cents')
            ->paginate(50);

        $this->refreshCount($shop, $model);

        return ContactResource::collection($contacts);
    }

    /** DELETE /api/herald/segments/{segment} — delete a merchant-created segment. */
    public function destroy(Request $request, string $segment): JsonResponse|Response
    {
        $shop = $this->shop($request);
        $model = $shop->segments()->findOrFail($segment);

        if ($model->is_system) {
            return $this->error('system_segment', 422);
        }

        $model->delete();

        return response()->noContent();
    }

    /**
     * Recompute the segment's live member count and cache it on the row.
     */
    private function refreshCount(Shop $shop, Segment $segment): void
    {
        $count = $this->members->query($shop, $segment)->count();

        if ($segment->cached_count !== $count) {
            $segment->update(['cached_count' => $count]);
        }
    }

    /**
     * Keep only the criteria keys that actually filter — a blank/zero value drops
     * out, so an "all opted-in" segment stores an empty object rather than noise.
     *
     * @param  array<string, mixed>  $criteria
     * @return array<string, mixed>
     */
    private function normalizeCriteria(array $criteria, ?string $currency): array
    {
        $normalized = [];

        $minOrders = (int) ($criteria['min_orders'] ?? 0);
        if ($minOrders > 0) {
            $normalized['min_orders'] = $minOrders;
        }

        // The client sends a major-unit amount (e.g. "200"); convert to minor units
        // with the shop's currency precision — never a flat ×100 (JPY has 0, KWD 3).
        $minSpend = Money::toMinorUnits((string) ($criteria['min_spend'] ?? ''), $currency);
        if ($minSpend > 0) {
            $normalized['min_spend_cents'] = $minSpend;
        }

        $tag = trim((string) ($criteria['tag'] ?? ''));
        if ($tag !== '') {
            $normalized['tag'] = $tag;
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'criteria' => ['sometimes', 'nullable', 'array'],
            'criteria.min_orders' => ['sometimes', 'nullable', 'integer', 'min:0'],
            // Major-unit decimal (e.g. "199.99"); `numeric` rejects junk before we convert.
            'criteria.min_spend' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'criteria.tag' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
    }

    private function error(string $code, int $status = 422, array $replace = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => __("errors.{$code}", $replace)], $status);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
