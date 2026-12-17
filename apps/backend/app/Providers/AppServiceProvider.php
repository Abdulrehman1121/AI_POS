<?php

namespace App\Providers;

use App\Support\TenantManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantManager::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('staff-workspace', function (Request $request): array {
            $actor = $request->user()?->id ?? $request->ip();
            $bucket = $request->isMethod('GET') ? 'read' : 'write';

            return [
                Limit::perMinute($bucket === 'read' ? 480 : 90)->by($actor.':'.$bucket),
                Limit::perMinute(90)->by($actor.':'.$bucket.':'.$request->route()->uri()),
            ];
        });
    }
}
