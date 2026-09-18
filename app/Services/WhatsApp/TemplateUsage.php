<?php

namespace App\Services\WhatsApp;

use App\Models\Shop;
use Illuminate\Support\Collection;

/**
 * Which automations and campaigns reference each template, resolved by NAME —
 * templates are referenced by name string across campaigns.template_name,
 * automation_steps.template_name and automations.config.templateName, never by FK
 * (see the tech-debt note in TASKS.md). Powers the "Used in" column, the
 * delete-confirm warning, and the post-delete cleanup.
 */
class TemplateUsage
{
    /**
     * name => {automations: string[], campaigns: string[]} for every referenced
     * template name in the shop. A handful of queries, independent of template count.
     *
     * @return array<string, array{automations: list<string>, campaigns: list<string>}>
     */
    public function map(Shop $shop): array
    {
        $usage = [];
        $add = function (string $name, string $kind, string $label) use (&$usage): void {
            $usage[$name] ??= ['automations' => [], 'campaigns' => []];
            if (! in_array($label, $usage[$name][$kind], true)) {
                $usage[$name][$kind][] = $label;
            }
        };

        // Automations reference a template via their steps and/or the Node-style
        // config.templateName. Eager-load steps so this stays two queries, not N.
        foreach ($shop->automations()->with('steps:id,automation_id,template_name')->get(['id', 'name', 'config']) as $automation) {
            foreach ($this->namesFor($automation) as $name) {
                $add($name, 'automations', (string) $automation->name);
            }
        }

        foreach ($shop->campaigns()->whereNotNull('template_name')->get(['id', 'name', 'template_name']) as $campaign) {
            $add((string) $campaign->template_name, 'campaigns', (string) $campaign->name);
        }

        return $usage;
    }

    /**
     * A single template's usage breakdown.
     *
     * @return array{automations: list<string>, campaigns: list<string>}
     */
    public function forName(Shop $shop, string $name): array
    {
        return $this->map($shop)[$name] ?? ['automations' => [], 'campaigns' => []];
    }

    /**
     * Ids of the automations that reference $name — resolved in PHP (steps +
     * config) so it never depends on JSON-column SQL. Used by the post-delete
     * cleanup to pause them.
     *
     * @return Collection<int, int>
     */
    public function automationIdsFor(Shop $shop, string $name): Collection
    {
        return $shop->automations()
            ->with('steps:id,automation_id,template_name')
            ->get(['id', 'config'])
            ->filter(fn ($automation) => in_array($name, $this->namesFor($automation), true))
            ->pluck('id');
    }

    /**
     * The distinct template names a single automation references (steps + config).
     *
     * @return list<string>
     */
    private function namesFor(mixed $automation): array
    {
        $names = $automation->steps->pluck('template_name')->filter();
        if ($configName = data_get($automation->config, 'templateName')) {
            $names->push($configName);
        }

        return $names->map(fn ($name) => (string) $name)->unique()->values()->all();
    }
}
