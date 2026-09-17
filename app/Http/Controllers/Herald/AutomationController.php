<?php

namespace App\Http\Controllers\Herald;

use App\Enums\TemplateStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AutomationResource;
use App\Models\Automation;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Automations (item 31) — create, configure, turn on/off, and manage the steps
 * that send when a trigger fires. This is the authoring side only; the sends
 * themselves are enqueued by AutomationScheduler off the order ingest and drained
 * by the worker in item 34.
 */
class AutomationController extends Controller
{
    /** GET /api/herald/automations — list with a small metrics block. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $shop = $this->shop($request);

        $automations = $shop->automations()
            ->with('steps')
            ->orderByDesc('updated_at')
            ->get();

        return AutomationResource::collection($automations)->additional([
            'metrics' => [
                'revenue_cents' => (int) $automations->sum('revenue_cents'),
                'messages_sent' => (int) $automations->sum('sends_count'),
                'active_count' => $automations->where('status', 'active')->count(),
                'total_count' => $automations->count(),
            ],
        ]);
    }

    /** POST /api/herald/automations — create a draft automation (+ optional steps). */
    public function store(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $data = $this->validatePayload($request, creating: true);

        $automation = DB::transaction(function () use ($shop, $data): Automation {
            $automation = $shop->automations()->create([
                'name' => $data['name'],
                'trigger' => $data['trigger'],
                'category' => $data['category'] ?? 'custom',
                'status' => 'draft',
                'config' => $data['config'] ?? [],
            ]);

            if (array_key_exists('steps', $data)) {
                $this->syncSteps($automation, $data['steps'] ?? []);
            }

            return $automation;
        });

        return response()->json(new AutomationResource($automation->load('steps')), 201);
    }

    /** GET /api/herald/automations/{automation} — one automation with its steps. */
    public function show(Request $request, string $automation): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->automations()->with('steps')->findOrFail($automation);

        return response()->json(new AutomationResource($model));
    }

    /** PATCH /api/herald/automations/{automation} — update fields and/or replace steps. */
    public function update(Request $request, string $automation): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->automations()->findOrFail($automation);
        $data = $this->validatePayload($request, creating: false);

        DB::transaction(function () use ($model, $data): void {
            $fields = array_intersect_key($data, array_flip(['name', 'category', 'config']));
            if ($fields !== []) {
                $model->update($fields);
            }

            if (array_key_exists('steps', $data)) {
                $this->syncSteps($model, $data['steps'] ?? []);
            }
        });

        return response()->json(new AutomationResource($model->load('steps')));
    }

    /** POST /api/herald/automations/{automation}/activate — turn it on. */
    public function activate(Request $request, string $automation): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->automations()->with('steps')->findOrFail($automation);

        if (in_array($model->trigger, Automation::UNSUPPORTED_TRIGGERS, true)) {
            return $this->error('trigger_not_supported', "Herald can't run \"{$model->trigger}\" automations yet — there's no Shopify event to fire them.", 422);
        }

        $steps = $model->sendableSteps();
        if ($steps === []) {
            return $this->error('not_configured', 'Add at least one message with a template before turning this on.', 422);
        }

        $language = $model->sendLanguage();
        foreach ($steps as $step) {
            $approved = $shop->templates()
                ->where('name', $step['template_name'])
                ->where('language', $language)
                ->where('status', TemplateStatus::Approved)
                ->exists();

            if (! $approved) {
                return $this->error('template_not_approved', "The template \"{$step['template_name']}\" isn't approved yet, so this automation can't be turned on.", 422);
            }
        }

        $model->update(['status' => 'active']);

        return response()->json(new AutomationResource($model->load('steps')));
    }

    /** POST /api/herald/automations/{automation}/pause — turn it off. */
    public function pause(Request $request, string $automation): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->automations()->findOrFail($automation);

        $model->update(['status' => 'paused']);

        return response()->json(new AutomationResource($model->load('steps')));
    }

    /** DELETE /api/herald/automations/{automation} — delete it (steps cascade). */
    public function destroy(Request $request, string $automation): Response
    {
        $shop = $this->shop($request);
        $model = $shop->automations()->findOrFail($automation);

        $model->delete();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $creating): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            // Trigger is fixed at creation — you can't re-point an automation.
            'trigger' => [$creating ? 'required' : 'prohibited', Rule::in(Automation::TRIGGERS)],
            'category' => ['sometimes', 'nullable', Rule::in(['transactional', 'recovery', 'custom'])],
            'config' => ['sometimes', 'nullable', 'array'],
            'steps' => ['sometimes', 'nullable', 'array'],
            'steps.*.template_name' => ['nullable', 'string', 'max:512'],
            'steps.*.delay_minutes' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'steps.*.body' => ['nullable', 'string'],
        ]);
    }

    /** Replace an automation's steps wholesale, renumbering positions from 1. */
    private function syncSteps(Automation $automation, ?array $steps): void
    {
        $automation->steps()->delete();

        foreach (array_values($steps ?? []) as $index => $step) {
            $automation->steps()->create([
                'position' => $index + 1,
                'template_name' => $step['template_name'] ?? null,
                'delay_minutes' => (int) ($step['delay_minutes'] ?? 0),
                'body' => $step['body'] ?? null,
            ]);
        }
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
