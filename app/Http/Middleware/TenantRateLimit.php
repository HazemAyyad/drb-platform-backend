<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class TenantRateLimit
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(TenantContext::class);
        $limiter = new RateLimiter(Cache::store('file'));
        $key = 'tenant-rate:'.$context->store()->id.':user:'.$context->membership()->tenant_user_id.':'.$request->ip();
        $limit = max(1, (int) config('platform.tenant_rate_limit', 120));
        if ($limiter->tooManyAttempts($key, $limit)) {
            return response()->json(['code' => 'tenant_rate_limited'], 429)
                ->header('Retry-After', (string) $limiter->availableIn($key));
        }
        $limiter->hit($key, 60);

        return $next($request);
    }
}
