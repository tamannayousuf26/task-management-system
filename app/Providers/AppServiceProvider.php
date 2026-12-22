<?php

namespace App\Providers;

use App\Models\Task;
use App\Policies\TaskPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        Gate::policy(Task::class, TaskPolicy::class);

        // Bonus 3 — prevent a user from flooding the queue with thousands
        // of tasks in a short window. Applied to POST /api/tasks via the
        // `throttle.tasks` middleware alias (see ThrottleTaskCreation and
        // routes/api.php). General API traffic still gets Laravel's
        // default per-user/per-IP `api` limiter.
        RateLimiter::for('task-creation', function ($request) {
            return Limit::perMinute(30)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('api', function ($request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });
    }
}
