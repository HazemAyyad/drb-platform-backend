<?php

namespace App\Http\Middleware;

use App\Services\Platform\EmployeeOperationsWorkspace;
use App\Services\Platform\EmployeePrivateMedia;
use App\Services\Platform\SharedDebtStatement;
use App\Support\Platform\PlatformDatabase;
use App\Tenancy\TenantRuntime;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApplicationMode
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('platform.mode') === 'platform'
            && in_array($request->method(), ['GET', 'HEAD'], true)
            && in_array($request->path(), ['privacy-policy', 'data-deletion'], true)) {
            // Public legal information contains no tenant data and must not boot a tenant session.
            return response()->view('legal.'.($request->path() === 'privacy-policy' ? 'privacy-policy' : 'data-deletion'));
        }
        if (config('platform.mode') === 'platform'
            && preg_match('~^(?:public/)?iclock/(cdata|getrequest|devicecmd)/?$~D', $request->path(), $clock)) {
            return app(\App\Services\Platform\StandardFingerprintIngress::class)->handle($request, $clock[1]);
        }
        if (config('platform.mode') === 'platform' && in_array($request->method(), ['GET', 'HEAD'], true)
            && preg_match('~^s/([a-z0-9][a-z0-9-]{0,79})/meta-media/([a-f0-9]{64}\.[a-z0-9]{2,5})/([0-9]{10,11})/([a-f0-9]{64})$~D', $request->path(), $media)) {
            PlatformDatabase::assertConfigured();
            app(\App\Tenancy\PlatformConnectionWarmup::class)->connect();
            return app(\App\Services\Platform\MetaMedia::class)->show($request, $media[1], $media[2], (int) $media[3], $media[4]);
        }
        if(config('platform.mode') === 'platform' && preg_match('~^s/([a-z0-9][a-z0-9-]{0,79})/inventory(?:/|$)~D',$request->path(),$portal)) {
            PlatformDatabase::assertConfigured();
            return app(\App\Services\Platform\InventoryWebScope::class)->handle($request,$portal[1],$next);
        }
        if (config('platform.mode') === 'platform' && $request->isMethod('GET')
            && preg_match('~^s/([a-z0-9][a-z0-9-]{0,79})/debt-statement/([a-f0-9-]{36})$~D', $request->path(), $share)) {
            PlatformDatabase::assertConfigured();

            return app(SharedDebtStatement::class)->show($request, $share[1], $share[2]);
        }
        if ($request->is('api/platform', 'api/platform/*')) {
            abort_unless(config('platform.mode') === 'platform', 404);
            PlatformDatabase::assertConfigured();

            return app(PlatformApiBoundary::class)->handle($request, $next);
        }
        if ($request->is('platform', 'platform/*')) {
            if (config('platform.mode') !== 'platform') {
                abort(404);
            }
            PlatformDatabase::assertConfigured();
            // These sessions and login limits must not use tenant DB/cache.
            config()->set('session.driver', app()->environment('testing') ? 'array' : 'file');
            config()->set('session.cookie', 'retail_platform_session');
            config()->set('session.path', '/platform');

            return $next($request);
        }
        if (config('platform.mode') === 'platform' && $request->isMethod('get')
            && preg_match('~^s/[a-z0-9][a-z0-9-]{0,79}/products/[1-9][0-9]{0,15}$~D', $request->path())) {
            PlatformDatabase::assertConfigured();

            return $next($request);
        }
        if (config('platform.mode') === 'platform'
            && (in_array($request->method().' '.$request->path(), config('platform.tenant_routes', []), true)
                || \App\Services\Platform\SupermarketWorkspace::matches($request)
                || \App\Services\Platform\RestaurantWorkspace::matches($request)
                || EmployeeOperationsWorkspace::action($request) !== null
                || \App\Services\Platform\EmployeeView::entering($request)
                || EmployeePrivateMedia::matches($request)
                || config('platform.storefront_support_enabled') && preg_match('~^(?:GET api/platform-support/conversations(?:/[1-9][0-9]{0,18})?|POST api/platform-support/conversations/[1-9][0-9]{0,18}/(?:messages|read|typing|presence|messages/[1-9][0-9]{0,18}/reaction)|PUT api/platform-support/conversations/[1-9][0-9]{0,18}/status)$~D', $request->method().' '.$request->path()))) {
            PlatformDatabase::assertConfigured();

            return app(TenantRuntime::class)->handle($request, $next);
        }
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
