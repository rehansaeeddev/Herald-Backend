<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Models\Shop;
use App\Services\Contacts\ContactDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Contacts — list, stats and bulk consent (item 23a). CSV import is item 23b.
 */
class ContactController extends Controller
{
    public function __construct(private readonly ContactDirectory $contacts) {}

    /** GET /api/herald/contacts — paginated, filtered, sorted (shop-scoped). */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'consent' => ['sometimes', Rule::in(['subscribed', 'unsubscribed', 'none'])],
            'q' => ['sometimes', 'string', 'max:200'],
            'sort' => ['sometimes', Rule::in(array_keys(ContactDirectory::SORTS))],
            'dir' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $this->contacts->paginate($this->shop($request), [
            'consent' => $data['consent'] ?? null,
            'search' => $data['q'] ?? null,
            'sort' => $data['sort'] ?? null,
            'dir' => $data['dir'] ?? null,
            'per_page' => $data['per_page'] ?? 25,
        ]);

        return ContactResource::collection($paginator)->response();
    }

    /** GET /api/herald/contacts/stats — counts by consent + opt-in rate. */
    public function stats(Request $request): JsonResponse
    {
        return response()->json($this->contacts->stats($this->shop($request)));
    }

    /** POST /api/herald/contacts/consent — bulk consent change. */
    public function consent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'consent' => ['required', Rule::in(['subscribed', 'unsubscribed', 'none'])],
            'confirm_consent' => ['sometimes', 'boolean'],
        ]);

        // Subscribing needs the merchant to attest they have proof of opt-in.
        if ($data['consent'] === 'subscribed' && ! ($data['confirm_consent'] ?? false)) {
            return response()->json([
                'code' => 'consent_confirmation_required',
                'message' => 'Confirm you have proof these contacts opted in before subscribing them.',
            ], 422);
        }

        $shop = $this->shop($request);
        $updated = $this->contacts->setConsent($shop, $data['ids'], $data['consent'], $shop->domain);

        return response()->json(['updated' => $updated]);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
