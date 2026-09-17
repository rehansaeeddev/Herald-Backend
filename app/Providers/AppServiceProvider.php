<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Catch N+1s: throw on a lazy load in dev/test, log it in production
        // (prevention stays on everywhere so the production handler can fire).
        Model::preventLazyLoading();
        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
            // Keep Laravel's exemption: a freshly-created or unsaved model isn't
            // an N+1 — only relations pulled lazily on queried rows are.
            if (! $model->exists || $model->wasRecentlyCreated) {
                return;
            }

            if (app()->isProduction()) {
                logger()->warning('Lazy loaded ['.$relation.'] on ['.$model::class.'].');

                return;
            }

            throw new LazyLoadingViolationException($model, $relation);
        });
    }
}
