<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Observability requirement 15 (bonus: correlation/request ID). Every
 * request gets a unique id, echoed back as X-Request-Id and pushed onto
 * the log context so every log line written while handling this request
 * - including ones written later by the queued job it triggers, if the
 * job code also reads this - can be correlated back to the originating
 * HTTP call.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $request->header('X-Request-Id') ?: (string) Str::uuid();

        $request->attributes->set('request_id', $requestId);
        Log::shareContext(['request_id' => $requestId]);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }
}
