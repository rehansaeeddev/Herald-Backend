<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Automation extends Model
{
    use HasFactory;

    /** Every trigger the merchant can pick (the Node app's six). */
    public const TRIGGERS = [
        'cart_abandoned',
        'order_placed',
        'order_fulfilled',
        'order_delivered',
        'back_in_stock',
        'tagged_vip',
    ];

    /**
     * Triggers we can't fire yet — no Shopify webhook (order_delivered) or data
     * we don't ingest (back_in_stock inventory, tagged_vip customer tags). They
     * can be saved as drafts but never activated.
     */
    public const UNSUPPORTED_TRIGGERS = [
        'order_delivered',
        'back_in_stock',
        'tagged_vip',
    ];

    /** Triggers the backend actually fires — the only ones create/switch may use. */
    public static function supportedTriggers(): array
    {
        return array_values(array_diff(self::TRIGGERS, self::UNSUPPORTED_TRIGGERS));
    }

    /** False for an automation stuck on a trigger we can't fire yet (fixable in the builder). */
    public function triggerSupported(): bool
    {
        return ! in_array($this->trigger, self::UNSUPPORTED_TRIGGERS, true);
    }

    /** shop_id is intentionally excluded — create via $shop->automations(). */
    protected $fillable = [
        'name',
        'category',
        'trigger',
        'status',
        'config',
        'sends_count',
        'revenue_cents',
        'last_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'sends_count' => 'integer',
            'revenue_cents' => 'integer',
            'last_sent_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AutomationStep::class)->orderBy('position');
    }

    /** The language its sends go out in (send spec lives in config). */
    public function sendLanguage(): string
    {
        return (string) data_get($this->config, 'language', 'en_US');
    }

    /**
     * The steps that can actually send, each as {position, template_name,
     * delay_minutes}. Falls back to a single implicit step built from config
     * (templateName/delayMinutes) for the simple Node-style automations that
     * were never given rows in automation_steps.
     *
     * Requires steps to be loaded (preventLazyLoading is on).
     *
     * @return array<int, array{position: int, template_name: string, delay_minutes: int}>
     */
    public function sendableSteps(): array
    {
        $steps = $this->steps
            ->filter(fn (AutomationStep $step): bool => filled($step->template_name))
            ->map(fn (AutomationStep $step): array => [
                'position' => (int) $step->position,
                'template_name' => (string) $step->template_name,
                'delay_minutes' => (int) $step->delay_minutes,
            ])
            ->values()
            ->all();

        if ($steps !== []) {
            return $steps;
        }

        $template = (string) data_get($this->config, 'templateName', '');
        if ($template === '') {
            return [];
        }

        return [[
            'position' => 1,
            'template_name' => $template,
            'delay_minutes' => (int) data_get($this->config, 'delayMinutes', 60),
        ]];
    }
}
