<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApplicationMode
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('platform.mode') !== 'legacy') {
            // Fail closed: a flag must never expose legacy APIs as a tenant
            // runtime before store-scoped authentication and resolution exist.
            return response()->json([
                'message' => 'Platform runtime is not available yet.',
                'code' => 'platform_runtime_unavailable',
            ], 503);
        }

        return $next($request);
    }
}
