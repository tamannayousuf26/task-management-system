<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Thin alias around Laravel's built-in throttler bound to the
 * `task-creation` rate limiter defined in AppServiceProvider, so
 * routes/api.php can reference a readable middleware name.
 */
class ThrottleTaskCreation extends ThrottleRequests
{
    public function handle($request, \Closure $next, $maxAttempts = 30, $decayMinutes = 1, $prefix = '')
    {
        return parent::handle($request, $next, 'task-creation');
    }
}
