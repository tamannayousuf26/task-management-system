<?php

use App\Console\Commands\CleanupStaleTasks;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->api(prepend: [
            \App\Http\Middleware\AssignRequestId::class,
        ]);

        $middleware->alias([
            'throttle.tasks' => \App\Http\Middleware\ThrottleTaskCreation::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(function ($request, \Throwable $e) {
            return $request->is('api/*') || $request->expectsJson();
        });
    })
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule) {
        // Reclaim tasks stuck in "processing" for too long (worker crash, timeout, etc.)
        // and either retry them or mark them permanently failed. See CleanupStaleTasks.
        $schedule->command(CleanupStaleTasks::class)->everyFiveMinutes()->withoutOverlapping();
    })
    ->create();
