<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class InventoryWebParameters
{
    public function handle(Request $request, Closure $next)
    {
        if (config('platform.mode') === 'platform') {
            $request->route()->forgetParameter('slug');
        }

        return $next($request);
    }
}
