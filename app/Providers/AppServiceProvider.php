<?php

namespace App\Providers;

use App\Domains\Marketing\Listeners\SyncResendContact;
use App\Domains\Takeoff\Models\Drawing;
use App\Domains\Takeoff\Models\DrawingWorkspace;
use App\Domains\Takeoff\Policies\DrawingPolicy;
use App\Domains\Takeoff\Policies\DrawingWorkspacePolicy;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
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
        Event::listen(Registered::class, SyncResendContact::class);

        Gate::policy(DrawingWorkspace::class, DrawingWorkspacePolicy::class);
        Gate::policy(Drawing::class, DrawingPolicy::class);

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('ai', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });
    }
}
