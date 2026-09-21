<?php

namespace App\Http\Controllers\Herald;

use App\Enums\TemplateStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AutomationResource;
use App\Models\Automation;
use App\Models\Shop;
use App\Services\Commerce\AutomationStats;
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
    public function __construct(private readonly AutomationStats $stats) {}

    /** GET /api/herald/automations — list with a small metrics block. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $shop = $this->shop($request);

        $automations = $shop->automations()
            ->with('steps')
            ->orderByDesc('updated_at')
            ->get();

        // Live funnel counters for every row in one grouped query, stamped on.
        $statsMap = $this->stats->forShop($shop);
        foreach ($automations as $automation) {
            $this->stampStats($automation, $statsMap[$automation->id] ?? ['sent' => 0, 'delivered' => 0, 'read' => 0]);
        }

        $delivered = (int) $automations->sum('delivered_count');
        $read = (int) $automations->sum('read_count');

        // Real numbers only: messages sent + read rate + running-now. No revenue
        // (nothing attributes an order to an automation) and no "orders influenced".
        return AutomationResource::collection($automations)->additional([
            'metrics' => [
                'messages_sent' => (int) $automations->sum('sent_count'),
                'read_rate' => $delivered > 0 ? (int) round($read / $delivered * 100) : 0,
                'active_count' => $automations->where('status', 'active')->count(),
                'total_count' => $automations->count(),
            ],
        ]);
    }

    /** Stamp live {sent, delivered, read} counters onto an automation for the resource. */
    private function stampStats(Automation $automation, array $counts): void
    {
        $automation->setAttribute('sent_count', $counts['sent']);
        $automation->setAttribute('delivered_count', $counts['delivered']);
        $automation->setAttribute('read_count', $counts['read']);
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

        $this->stampStats($automation, ['sent' => 0, 'delivered' => 0, 'read' => 0]);

        return response()->json(new AutomationResource($automation->load('steps')), 201);
    }

    /** GET /api/herald/automations/{automation} — one automation with its steps. */
    public function show(Request $request, string $automation): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->automations()->with('steps')->findOrFail($automation);
        $this->stampStats($model, $this->stats->for($model));

        return response()->json(new AutomationResource($model));
    }

    /** PATCH /api/herald/automations/{automation} — update fields and/or replace steps. */
    public function update(Request $request, string $automation): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->automations()->findOrFail($automation);
        $data = $this->validatePayload($request, creating: false);

        // Changing the trigger of a LIVE automation would leave sends already
        // queued under the old trigger to still go out — so require it paused
        // first. (Steps may change while active: queued sends carry their own
        // template, so an edit only affects future firings.)
        if (array_key_exists('trigger', $data) && $data['trigger'] !== $model->trigger && $model->status === 'active') {
            return $this->error('automation_active_trigger', 422);
        }

        DB::transaction(function () use ($model, $data): void {
            $fields = array_intersect_key($data, array_flip(['name', 'category', 'trigger', 'config']));
            if ($fields !== []) {
                $model->update($fields);
            }

            if (array_key_exists('steps', $data)) {
                $this->syncSteps($model, $data['steps'] ?? []);
            }
        });

        $model->load('steps');
        $this->stampStats($model, $this->stats->for($model));

        return response()->json(new AutomationResource($model));
    }

    /** POST /api/herald/automations/{automation}/activate — turn it on. */
    public function activate(Request $request, string $automation): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->automations()->with('steps')->findOrFail($automation);

        if (in_array($model->trigger, Automation::UNSUPPORTED_TRIGGERS, true)) {
            return $this->error('trigger_not_supported', 422, ['trigger' => $model->trigger]);
        }

        $steps = $model->sendableSteps();
        if ($steps === []) {
            return $this->error('not_configured', 422);
        }

        $language = $model->sendLanguage();
        foreach ($steps as $step) {
            $approved = $shop->templates()
                ->where('name', $step['template_name'])
                ->where('language', $language)
                ->where('status', TemplateStatus::Approved)
                ->exists();

            if (! $approved) {
                return $this->error('template_not_approved', 422, ['template' => $step['template_name']]);
            }
        }

        $model->update(['status' => 'active']);
        $this->stampStats($model, $this->stats->for($model));

        return response()->json(new AutomationResource($model->load('steps')));
    }

    /** POST /api/herald/automations/{automation}/pause — turn it off. */
    public function pause(Request $request, string $automation): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->automations()->findOrFail($automation);

        $model->update(['status' => 'paused']);

        // Turning it off must stop messages already queued under it — otherwise a
        // delayed step scheduled for later would still send, contradicting the UI.
        // Same cancellation path as a template delete. Turning it back on enqueues
        // fresh rows on the next trigger; these cancelled ones are never revived.
        $shop->scheduledSends()
            ->where('kind', 'automation_send')
            ->where('automation_id', $model->id)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled', 'last_error' => 'automation_paused']);

        $this->stampStats($model, $this->stats->for($model));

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
            // Only triggers the backend actually fires. Update may switch the
            // trigger so an automation stuck on an unsupported one is fixable.
            'trigger' => [$creating ? 'required' : 'sometimes', Rule::in(Automation::supportedTriggers())],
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

    private function error(string $code, int $status = 422, array $replace = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => __("errors.{$code}", $replace)], $status);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
