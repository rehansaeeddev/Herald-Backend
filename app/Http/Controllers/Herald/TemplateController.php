<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\TemplateResource;
use App\Models\Shop;
use App\Models\Template;
use App\Services\WhatsApp\Exceptions\CountryCodeRequired;
use App\Services\WhatsApp\Exceptions\InvalidPhoneNumber;
use App\Services\WhatsApp\Exceptions\NotATestNumber;
use App\Services\WhatsApp\Exceptions\TemplateInUse;
use App\Services\WhatsApp\Exceptions\TemplateNotApproved;
use App\Services\WhatsApp\Exceptions\TemplateParamsIncomplete;
use App\Services\WhatsApp\Exceptions\TemplateShared;
use App\Services\WhatsApp\Exceptions\TestSendThrottled;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use App\Services\WhatsApp\TemplateManager;
use App\Services\WhatsApp\TemplateUsage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * WhatsApp message templates. Read side is item 22a; create/edit/delete, drafts,
 * submit-for-review and test-send are item 22b. Every row is scoped to the
 * current shop, and errors use our machine-readable {code, message} bodies
 * (never 401 — see the reply flow).
 */
class TemplateController extends Controller
{
    public function __construct(
        private readonly TemplateManager $templates,
        private readonly TemplateUsage $usage,
    ) {}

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

        // Stamp each template with who references it (a few queries total, not one
        // per row) so the list can show "Used in N" and warn before a breaking delete.
        $templates = $query->get();
        $usage = $this->usage->map($this->shop($request));
        $templates->each(fn (Template $t) => $t->setAttribute(
            'used_by',
            $usage[$t->name] ?? ['automations' => [], 'campaigns' => []],
        ));

        return response()->json(['templates' => TemplateResource::collection($templates)]);
    }

    /** GET /api/herald/templates/{template} — one template, 404 if another shop's. */
    public function show(Request $request, string $template): JsonResponse
    {
        $model = $this->find($request, $template);
        $model->setAttribute('used_by', $this->usage->forName($this->shop($request), (string) $model->name));

        return response()->json(['template' => new TemplateResource($model)]);
    }

    /** POST /api/herald/templates/sync — pull the WABA's templates from Meta. */
    public function sync(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        try {
            $count = $this->templates->sync($shop);
        } catch (WhatsAppReauthRequired $e) {
            return $this->error('reauth_required', 409);
        } catch (WhatsAppNotConnected $e) {
            return $this->error('not_connected', 422);
        } catch (WhatsAppApiException $e) {
            return $this->error('sync_failed', 502);
        }

        return response()->json([
            'synced' => $count,
            'templates' => TemplateResource::collection(
                $shop->templates()->orderByDesc('updated_at')->get(),
            ),
        ]);
    }

    /**
     * POST /api/herald/templates — create a draft, or (mode=submit) create it on
     * Meta and submit for review.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateTemplate($request);
        $shop = $this->shop($request);
        $submit = $request->input('mode') === 'submit';

        if ($submit && $error = $this->bodyPositionError($data['body'])) {
            return $error;
        }

        try {
            // For a submit, save + submit atomically: if Meta rejects it, roll the
            // draft back so the name is free to retry (no orphaned draft).
            $template = $submit
                ? DB::transaction(fn () => $this->templates->submit($shop, $this->templates->saveDraft($shop, $data), $data))
                : $this->templates->saveDraft($shop, $data);
        } catch (UniqueConstraintViolationException) {
            return $this->nameTaken();
        } catch (WhatsAppApiException $e) {
            return $this->metaWriteError($e);
        }

        return response()->json(['template' => new TemplateResource($template->refresh())], 201);
    }

    /**
     * PATCH /api/herald/templates/{template} — edit a draft's fields (stays a
     * draft). Approved templates change only by submitting a new version.
     */
    public function update(Request $request, string $template): JsonResponse
    {
        $model = $this->find($request, $template);

        if (! $model->is_draft) {
            return $this->error('not_a_draft', 422);
        }

        $data = $this->validateTemplate($request);

        try {
            $updated = $this->templates->saveDraft($this->shop($request), $data, $model);
        } catch (UniqueConstraintViolationException) {
            return $this->nameTaken();
        }

        return response()->json(['template' => new TemplateResource($updated->refresh())]);
    }

    /**
     * POST /api/herald/templates/{template}/submit — submit for review. A draft
     * is created on Meta; a synced template is edited. Both land in_review.
     */
    public function submit(Request $request, string $template): JsonResponse
    {
        $model = $this->find($request, $template);
        $data = $this->validateTemplate($request);

        if ($error = $this->bodyPositionError($data['body'])) {
            return $error;
        }

        try {
            $submitted = $this->templates->submit($this->shop($request), $model, $data);
        } catch (UniqueConstraintViolationException) {
            return $this->nameTaken();
        } catch (WhatsAppApiException $e) {
            return $this->metaWriteError($e);
        }

        return response()->json(['template' => new TemplateResource($submitted->refresh())]);
    }

    /**
     * DELETE /api/herald/templates/{template} — delete a draft locally, or delete
     * a synced template on Meta. Refuses (409 template_shared) when another shop
     * on the WABA uses it, unless ?confirm=1.
     */
    public function destroy(Request $request, string $template): JsonResponse
    {
        $model = $this->find($request, $template);

        try {
            $this->templates->delete($this->shop($request), $model, $request->boolean('confirm'));
        } catch (TemplateInUse $e) {
            return response()->json([
                'code' => 'template_in_use',
                'message' => __('errors.template_in_use'),
                'used_by' => $e->usage,
            ], 409);
        } catch (TemplateShared $e) {
            return response()->json([
                'code' => 'template_shared',
                'message' => __('errors.template_shared'),
                'shops' => $e->shops,
            ], 409);
        } catch (WhatsAppReauthRequired $e) {
            return $this->error('reauth_required', 409);
        } catch (WhatsAppNotConnected $e) {
            return $this->error('not_connected', 422);
        } catch (WhatsAppApiException $e) {
            return $this->error('delete_failed', 502);
        }

        return response()->json(['ok' => true]);
    }

    /** POST /api/herald/templates/{template}/test-send — send a test message. */
    public function testSend(Request $request, string $template): JsonResponse
    {
        $model = $this->find($request, $template);

        $request->validate([
            'to' => ['required', 'string', 'max:32'],
            'header_media' => ['sometimes', 'string', 'max:2000'],
            'header_text' => ['sometimes', 'string', 'max:200'],
            'body' => ['sometimes', 'array'],
            'buttons' => ['sometimes', 'array'],
        ]);
        $params = $request->only(['to', 'header_media', 'header_text', 'body', 'buttons']);

        try {
            $wamid = $this->templates->testSend($this->shop($request), $model, $params);
        } catch (TemplateNotApproved $e) {
            return $this->error('template_not_approved', 422, ['template' => $model->name]);
        } catch (TemplateParamsIncomplete $e) {
            return $this->error('params_incomplete', 422);
        } catch (NotATestNumber $e) {
            return $this->error('not_a_test_number', 422);
        } catch (TestSendThrottled $e) {
            return response()->json([
                'code' => 'rate_limited',
                'message' => __('errors.rate_limited'),
                'retry_after' => $e->retryAfter,
            ], 429);
        } catch (CountryCodeRequired $e) {
            return $this->error('country_code_required', 422);
        } catch (InvalidPhoneNumber $e) {
            return $this->error('invalid_phone', 422, ['value' => $e->value ?? '']);
        } catch (WhatsAppReauthRequired $e) {
            return $this->error('reauth_required', 409);
        } catch (WhatsAppNotConnected $e) {
            return $this->error('not_connected', 422);
        } catch (WhatsAppApiException $e) {
            return $this->error('send_failed', 502);
        }

        return response()->json(['wamid' => $wamid]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTemplate(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'category' => ['required', Rule::in(['marketing', 'utility', 'authentication'])],
            'language' => ['required', 'string', 'max:20'],
            'body' => ['required', 'string', 'max:1024'],
            'footer' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:10'],
            'buttons.*.type' => ['required_with:buttons', Rule::in(['visit_website', 'quick_reply', 'copy_code', 'call'])],
            'buttons.*.text' => ['nullable', 'string', 'max:25'],
            'buttons.*.value' => ['nullable', 'string', 'max:2000'],
            'values' => ['nullable', 'array'],
        ], [
            'name.regex' => 'The template name must use only lowercase letters, numbers and underscores.',
        ]);

        $data['buttons'] ??= [];
        $data['values'] ??= [];

        return $data;
    }

    /** Meta rejects a body that starts or ends with a variable — fail fast. */
    private function bodyPositionError(string $body): ?JsonResponse
    {
        $trimmed = trim($body);

        if (preg_match('/^\{\{\s*[a-z0-9_]+\s*\}\}/i', $trimmed)
            || preg_match('/\{\{\s*[a-z0-9_]+\s*\}\}$/i', $trimmed)) {
            return $this->error('invalid_body', 422);
        }

        return null;
    }

    private function metaWriteError(WhatsAppApiException $e): JsonResponse
    {
        return match (true) {
            $e instanceof WhatsAppReauthRequired => $this->error('reauth_required', 409),
            $e instanceof WhatsAppNotConnected => $this->error('not_connected', 422),
            // Meta's create/edit validation messages are user-actionable — 422, not 502.
            default => $this->error('template_write_failed', 422),
        };
    }

    private function nameTaken(): JsonResponse
    {
        return $this->error('name_taken', 422);
    }

    private function find(Request $request, string $template): Template
    {
        return $this->shop($request)->templates()->findOrFail($template);
    }

    /** Escapes LIKE wildcards so a user's %, _ or \ is matched literally. */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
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
