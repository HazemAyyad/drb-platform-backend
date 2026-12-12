<?php

namespace App\Http\Middleware;

use App\Services\Platform\CentralIdentity;
use App\Services\Platform\PlatformApiContext;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\PlatformConnectionWarmup;
use App\Tenancy\TenantAccessDenied;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PlatformApiBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(PlatformApiContext::class);
        $context->clear();
        $guard = Auth::getDefaultDriver();
        $resolver = $request->getUserResolver();
        $requestId = (string) Str::uuid();
        Auth::forgetGuards();
        try {
            app(PlatformConnectionWarmup::class)->connect();
            $publicBranding = $request->isMethod('get') && preg_match('~^api/platform/public/stores/[a-z0-9][a-z0-9-]{0,79}/(?:startup|engagement|branding|bootstrap|home|catalog|categories|information|(?:products|catalog-products|legacy-products)/[1-9][0-9]{0,15}|products/[1-9][0-9]{0,15}/(?:related|reviews)|media/[a-zA-Z0-9._/-]+)$~D', $request->path())
                || $request->isMethod('head') && preg_match('~^api/platform/public/stores/[a-z0-9][a-z0-9-]{0,79}/media/[a-zA-Z0-9._/-]+$~D', $request->path());
            $publicBranding = $publicBranding || ($request->isMethod('post') && preg_match('~^api/platform/public/stores/[a-z0-9][a-z0-9-]{0,79}/engagement$~D', $request->path()));
            $public = $request->isMethod('post') && ($request->is('api/platform/auth/login', 'api/platform/auth/recovery/request', 'api/platform/auth/recovery/reset',
                'api/platform/auth/organization-registration/start', 'api/platform/auth/organization-registration/verify',
                'api/platform/auth/organization-registration/resend')
                || preg_match('~^api/platform/invitations/[a-f0-9-]{36}/(?:accept|check)$~D', $request->path()));
            $public = $public || ($request->isMethod('get') && $request->is('api/platform/public/app-update'));
            $customer = (in_array($request->method(), ['GET', 'POST'], true) && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/engagement$~D', $request->path()))
                || (in_array($request->method(), ['POST', 'DELETE'], true) && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/devices$~D', $request->path()))
                || ($request->isMethod('get') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/realtime$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/realtime/auth$~D', $request->path()))
                || ($request->isMethod('get') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/notifications$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/(?:profile/avatar|support/(?:[1-9][0-9]{0,18}/)?images)$~D', $request->path()))
                || ($request->isMethod('get') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/images/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/(?:notifications/[1-9][0-9]{0,15}/read|account/deactivate)$~D', $request->path()))
                || ($request->isMethod('put') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/account/password$~D', $request->path()))
                || (in_array($request->method(), ['GET', 'POST', 'PUT'], true) && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/products/[1-9][0-9]{0,15}/reviews(?:/[1-9][0-9]{0,15})?$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/(?:login|register|logout)$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/recovery/(?:request|verify|reset)$~D', $request->path()))
                || ($request->isMethod('get') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/profile$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/addresses$~D', $request->path()))
                || ($request->isMethod('put') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/(?:profile|addresses/[1-9][0-9]{0,18}(?:/default)?)$~D', $request->path()))
                || ($request->isMethod('delete') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/addresses/[1-9][0-9]{0,18}$~D', $request->path()))
                || ($request->isMethod('get') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/support(?:/[1-9][0-9]{0,18})?$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/support(?:/[1-9][0-9]{0,18}/(?:messages|read|typing|presence|messages/[1-9][0-9]{0,18}/reaction))?$~D', $request->path()))
                || ($request->isMethod('get') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/(?:me|collections|orders(?:/[1-9][0-9]{0,18})?|checkout/options)$~D', $request->path()))
                || ($request->isMethod('get') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/checkout/cities/[1-9][0-9]{0,15}/villages$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/checkout/(?:quote|confirm)$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/cart/merge$~D', $request->path()))
                || ($request->isMethod('get') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/(?:catalog|home|categories|information|products/[1-9][0-9]{0,15}(?:/related)?)$~D', $request->path()))
                || ($request->isMethod('post') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/orders/[1-9][0-9]{0,18}/cancel$~D', $request->path()))
                || ($request->isMethod('put') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/(?:cart|favorites)$~D', $request->path()))
                || ($request->isMethod('delete') && preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/cart$~D', $request->path()));
            $fingerprint=in_array($request->method(),['GET','POST'],true) && preg_match('~^api/platform/fingerprint/[a-f0-9-]{36}/iclock/(?:cdata|getrequest|devicecmd)$~D',$request->path());
            if (! $fingerprint && ! $customer && ! $publicBranding && (! $public || $request->bearerToken())) {
                [$context->user, $context->session] = app(CentralIdentity::class)->authenticate($request->bearerToken());
            }
            if ($context->user) {
                Auth::guard('platform-api')->setUser($context->user);
                Auth::shouldUse('platform-api');
            }
            $request->setUserResolver(fn () => $context->user);
            $limiter = new RateLimiter(Cache::store('file'));
            $key = 'platform-api:'.hash('sha256', ($context->user?->id ?? $request->ip()).'|'.$request->ip());
            if ($limiter->tooManyAttempts($key, 120)) {
                throw new TenantAccessDenied('platform_rate_limited', 429);
            }
            $limiter->hit($key, 60);
            $response = $next($request);
        } catch (HttpResponseException $error) {
            $response = $error->getResponse();
        } catch (ValidationException $error) {
            $response = response()->json(['code' => 'validation_failed', 'errors' => $error->errors()], 422);
        } catch (OperationFailed $error) {
            $response = response()->json(['code' => 'store_operation_busy'], 409);
        } catch (HttpExceptionInterface $error) {
            $response = response()->json(['code' => 'platform_request_rejected'], $error->getStatusCode());
        } catch (\Throwable $error) {
            Log::warning('platform.api_failed', ['request_id' => $requestId, 'exception_type' => class_basename($error)]);
            $response = response()->json(['code' => 'platform_request_failed'], 500);
        } finally {
            $context->clear();
            Auth::forgetGuards()->shouldUse($guard);
            $request->setUserResolver($resolver);
        }
        $response->headers->set('X-Request-ID', $requestId);
        if ($request->is('api/platform/customer/*')) {
            $response->headers->set('Cache-Control', 'no-store');
        }

        return $response;
    }
}
