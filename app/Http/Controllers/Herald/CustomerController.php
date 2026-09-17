<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\WhatsApp\CustomerLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function __construct(private readonly CustomerLookup $lookup) {}

    /** Search Shopify customers for the "new conversation" picker. */
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json($this->lookup->search($this->shop($request), $data['q'] ?? ''));
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
