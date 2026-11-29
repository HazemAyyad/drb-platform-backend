<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (config('platform.mode') === 'platform' && $user?->type === 'employee'
            && $request->isMethod('GET') && $request->path() === 'api/app/settings') {
            return $next($request);
        }

        if (!$user || $user->type !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Admins only.',
            ], config('platform.mode') === 'platform' ? 403 : 200);
        }

        return $next($request);
    }
}
