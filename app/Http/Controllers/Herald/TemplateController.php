<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\TemplateResource;
use App\Models\Shop;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use App\Services\WhatsApp\TemplateManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * WhatsApp message templates — read side (item 22a). Every row is scoped to the
 * current shop; writes and test-send arrive in item 22b.
 */
class TemplateController extends Controller
{
    public function __construct(private readonly TemplateManager $templates) {}

    /** GET /api/herald/templates — the shop's templates (drafts + synced). */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'max:32'],
            'category' => ['sometimes', 'string', 'max:32'],
            'q' => ['sometimes', 'string', 'max:200'],
        ]);

        $query = $this->shop($request)->templates()->orderByDesc('updated_at');

        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (! empty($data['category'])) {
            $query->where('category', $data['category']);
        }
        if (! empty($data['q'])) {
            $pattern = '%'.$this->escapeLike($data['q']).'%';
            $query->where(fn ($q) => $q
                ->whereRaw("name LIKE ? ESCAPE '\\'", [$pattern])
                ->orWhereRaw("body LIKE ? ESCAPE '\\'", [$pattern]));
        }

        return response()->json(['templates' => TemplateResource::collection($query->get())]);
    }

    /** GET /api/herald/templates/{template} — one template, 404 if another shop's. */
    public function show(Request $request, string $template): JsonResponse
    {
        $model = $this->shop($request)->templates()->findOrFail($template);

        return response()->json(['template' => new TemplateResource($model)]);
    }

    /** POST /api/herald/templates/sync — pull the WABA's templates from Meta. */
    public function sync(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        try {
            $count = $this->templates->sync($shop);
        } catch (WhatsAppReauthRequired $e) {
            return $this->error('reauth_required', $e->getMessage(), 409);
        } catch (WhatsAppNotConnected $e) {
            return $this->error('not_connected', $e->getMessage(), 422);
        } catch (WhatsAppApiException $e) {
            return $this->error('sync_failed', $e->getMessage(), 502);
        }

        return response()->json([
            'synced' => $count,
            'templates' => TemplateResource::collection(
                $shop->templates()->orderByDesc('updated_at')->get(),
            ),
        ]);
    }

    /** Escapes LIKE wildcards so a user's %, _ or \ is matched literally. */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
