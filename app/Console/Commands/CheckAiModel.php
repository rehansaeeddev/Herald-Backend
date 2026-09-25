<?php

namespace App\Console\Commands;

use App\Services\Ai\ChatClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Verifies the configured AI model actually exists in the provider's catalogue
 * and caches the result for the dashboard health row. We learned the hard way
 * that a stale model id only 404s at call time (item 42 stage 2); this surfaces
 * it before a shopper ever hits it. The health endpoint stays free of live
 * calls — it reads this cached result, like the Meta token check.
 */
class CheckAiModel extends Command
{
    protected $signature = 'ai:check-model';

    protected $description = 'Check the configured AI model exists in the provider catalogue; cache the result for the dashboard.';

    /** Cache key holding ['ok' => bool, 'checked_at' => iso8601]. */
    public const CACHE_KEY = 'ai:model_health';

    public function handle(ChatClient $ai): int
    {
        if (! $ai->configured()) {
            // AI is off — no model to vouch for.
            Cache::forget(self::CACHE_KEY);
            $this->info('AI is not configured; nothing to check.');

            return self::SUCCESS;
        }

        $models = $ai->availableModels();

        if ($models === null) {
            // Couldn't reach the catalogue — a transient blip. Leave the previous
            // status rather than false-alarming the merchant.
            $this->warn('Could not reach the model catalogue; keeping the previous status.');

            return self::SUCCESS;
        }

        $model = $ai->model();
        $ok = in_array($model, $models, true);

        Cache::put(self::CACHE_KEY, ['ok' => $ok, 'checked_at' => now()->toIso8601String()], now()->addHours(25));

        $this->info($ok
            ? "AI model '{$model}' is available."
            : "AI model '{$model}' is NOT in the provider catalogue.");

        return self::SUCCESS;
    }
}
