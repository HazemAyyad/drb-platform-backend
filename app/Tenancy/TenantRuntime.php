<?php

namespace App\Tenancy;

use App\Models\Platform\StoreAccessToken;
use App\Models\User;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\StoreOperationLock;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class TenantRuntime
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(TenantContext::class);
        if ($context->active()) {
            throw new \LogicException('Tenant context was not cleared before the request.');
        }
        $originalDefault = DB::getDefaultConnection();
        $originalGuard = Auth::getDefaultDriver();
        $originalResolver = $request->getUserResolver();
        $originalLocale = app()->getLocale();
        $logKeys = ['store_uuid', 'organization_uuid', 'platform_user_uuid', 'tenant_user_id', 'request_id'];
        $originalLog = array_diff_key(Log::sharedContext(), array_flip($logKeys));
        $requestId = (string) Str::uuid();
        Log::withoutContext($logKeys)->flushSharedContext()->shareContext($originalLog + ['request_id' => $requestId]);
        Auth::forgetGuards();
        $release = null;
        try {
            if ($request->allFiles() !== []) {
                throw new TenantAccessDenied('tenant_uploads_not_available', 503);
            }
            $token = $this->authenticate($request);
            $release = app(StoreOperationLock::class)->acquire($token->store_id);
            $membership = app(StoreResolver::class)->fromToken($token);
            $store = $membership->store;
            $this->assertSelectors($request, $store->id, $store->organization_id);
            $context->activate($store, $membership, $token);
            Log::shareContext(['store_uuid' => $store->id, 'organization_uuid' => $store->organization_id,
                'platform_user_uuid' => $membership->platform_user_id, 'tenant_user_id' => $membership->tenant_user_id]);
            app(TenantConnectionManager::class)->connect($context);
            $localUser = User::on($context->connectionName())->find($membership->tenant_user_id);
            if (! $localUser || $localUser->is_blocked
                || ($membership->role === 'employee' ? $localUser->type !== 'employee' : $localUser->type !== 'admin')
                || ($localUser->type === 'employee' && (! $localUser->employee || $localUser->employee->is_suspended))) {
                throw new TenantAccessDenied('tenant_user_unavailable');
            }
            $localUser->withAccessToken($token);
            Auth::guard('sanctum')->setUser($localUser);
            Auth::shouldUse('sanctum');
            $request->setUserResolver(fn ($guard = null) => Auth::guard($guard ?: 'sanctum')->user());
            $token->forceFill(['last_used_at' => now()])->save();
            $response = $next($request);
            // A delayed callback/stream could run after connection cleanup.
            if ($response instanceof StreamedResponse) {
                throw new TenantAccessDenied('tenant_streaming_not_available', 503);
            }
        } catch (HttpResponseException $error) {
            $response = $error->getResponse();
        } catch (OperationFailed $error) {
            $response = response()->json(['code' => 'tenant_operation_busy'], 409);
        } catch (ValidationException $error) {
            $response = response()->json(['message' => 'تعذر التحقق من المدخلات.', 'errors' => $error->errors()], 422);
        } catch (HttpExceptionInterface $error) {
            $response = response()->json(['code' => 'tenant_request_rejected'], $error->getStatusCode());
        } catch (\Throwable $error) {
            Log::warning('tenant.request_failed', ['exception_type' => class_basename($error)]);
            $response = response()->json(['code' => 'tenant_request_failed', 'message' => 'تعذر تنفيذ الطلب.'], 500);
        } finally {
            if ($context->active()) {
                $name = $context->connectionName();
                DB::purge($name);
                $connections = config('database.connections');
                unset($connections[$name]);
                config()->set('database.connections', $connections);
            }
            DB::setDefaultConnection($originalDefault);
            $context->clear();
            Auth::forgetGuards()->shouldUse($originalGuard);
            $request->setUserResolver($originalResolver);
            app()->setLocale($originalLocale);
            Log::withoutContext($logKeys)->flushSharedContext()->shareContext($originalLog);
            if ($release) {
                $release();
            }
        }
        $response->headers->set('X-Request-ID', $requestId);

        return $response;
    }

    private function authenticate(Request $request): StoreAccessToken
    {
        $bearer = (string) $request->bearerToken();
        if (! preg_match('/^rtp_([a-f0-9-]{36})\.([a-f0-9]{64})$/D', $bearer, $parts)) {
            throw new TenantAccessDenied('store_token_required', 401);
        }
        $token = StoreAccessToken::query()->find($parts[1]);
        if (! $token || ! hash_equals($token->token_hash, hash('sha256', $parts[2]))) {
            throw new TenantAccessDenied('store_token_invalid', 401);
        }

        return $token;
    }

    private function assertSelectors(Request $request, string $storeId, string $organizationId): void
    {
        $selectors = ['store_id' => $storeId, 'store_uuid' => $storeId, 'tenant_id' => $storeId,
            'organization_id' => $organizationId, 'organization_uuid' => $organizationId];
        foreach ($selectors as $key => $expected) {
            if ($request->exists($key) && (! is_string($request->input($key)) || strtolower($request->input($key)) !== $expected)) {
                throw new TenantAccessDenied('store_selector_mismatch');
            }
        }
        foreach (['X-Store-ID', 'X-Store-UUID', 'X-Tenant-ID'] as $key) {
            if ($request->hasHeader($key) && strtolower((string) $request->header($key)) !== $storeId) {
                throw new TenantAccessDenied('store_selector_mismatch');
            }
        }
        foreach (['database', 'database_name', 'db_database', 'db_connection', 'connection', 'connection_config'] as $key) {
            if ($request->exists($key)) {
                throw new TenantAccessDenied('database_selector_forbidden');
            }
        }
    }
}
