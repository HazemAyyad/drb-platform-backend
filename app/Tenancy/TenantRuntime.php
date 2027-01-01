<?php

namespace App\Tenancy;

use App\Models\Platform\Store;
use App\Models\Platform\StoreAccessToken;
use App\Models\User;
use App\Services\Platform\EmployeeAccountWorkspace;
use App\Services\Platform\EmployeeOperationsWorkspace;
use App\Services\Platform\EmployeePrivateMedia;
use App\Services\Platform\PlatformAudit;
use App\Services\Platform\SupportAccess;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\StoreOperationLock;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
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
        $logKeys = ['store_uuid', 'organization_uuid', 'platform_user_uuid', 'tenant_user_id', 'request_id', 'support_session_uuid'];
        $originalLog = array_diff_key(Log::sharedContext(), array_flip($logKeys));
        $requestId = (string) Str::uuid();
        Log::withoutContext($logKeys)->flushSharedContext()->shareContext($originalLog + ['request_id' => $requestId]);
        Auth::forgetGuards();
        $release = null;
        $support = null;
        try {
            if ($request->allFiles() !== [] && ! in_array($request->method().' '.$request->path(), EmployeePrivateMedia::UPLOAD_ROUTES, true)
                && ! \App\Services\Platform\EmployeeSupportWorkspace::upload($request)
                && ! \App\Services\Platform\SalesOperationsWorkspace::upload($request)
                && ! \App\Services\Platform\CustomerSupportImages::upload($request)
                && ! \App\Services\Platform\InventoryWorkspace::upload($request)
                && ! \App\Services\Platform\PurchasesWorkspace::upload($request)
                && ! \App\Services\Platform\ChecksWorkspace::upload($request)
                && ! \App\Services\Platform\MaintenanceWorkspace::upload($request)
                && ! \App\Services\Platform\FinanceWorkspace::upload($request)
                && ! \App\Services\Platform\BusinessWorkspace::upload($request)
                && ! \App\Services\Platform\GeneralDataWorkspace::upload($request)
                && ! \App\Services\Platform\SocialWorkspace::upload($request)
                && ! \App\Services\Platform\NotificationWorkspace::upload($request)
                && ! preg_match('~^POST api/employees/[1-9][0-9]{0,17}/points/(?:add|deduct)$~D', $request->method().' '.$request->path())
                && ! \App\Services\Platform\NotesWorkspace::upload($request)) {
                throw new TenantAccessDenied('tenant_uploads_not_available', 503);
            }
            app(PlatformConnectionWarmup::class)->connect();
            $privateMedia = EmployeePrivateMedia::matches($request);
            $token = $privateMedia
                ? app(EmployeePrivateMedia::class)->authenticate($request) : $this->authenticate($request);
            // A screen loads several private images concurrently. Keep the
            // tenant lock and revalidation, but let these bounded reads queue
            // briefly instead of randomly rejecting sibling image requests.
            $dashboardRead = in_array($request->method().' '.$request->path(), [
                'GET api/admin/home/page/data', 'GET api/online-store/dashboard',
            ], true);
            $release = app(StoreOperationLock::class)->acquire($token->store_id, $privateMedia || $dashboardRead ? 5 : 0);
            if ($token->support_session_id) {
                $support = app(SupportAccess::class)->requireSession($token);
                $store = Store::findOrFail($support->store_id);
            } else {
                $membership = app(StoreResolver::class)->fromToken($token);
                $store = $membership->store;
            }
            $this->assertSelectors($request, $store->id, $store->organization_id);
            $workspace = match (true) {
                \App\Services\Platform\SupermarketWorkspace::matches($request) => 'supermarket',
                \App\Services\Platform\RestaurantWorkspace::matches($request) => 'restaurant',
                default => null,
            };
            if ($workspace !== null
                && ($support || \App\Services\Platform\StoreActivity::workspace($store) !== $workspace
                    || ! in_array($membership->role, ['owner', 'manager', 'employee'], true))) {
                throw new TenantAccessDenied($workspace.'_access_denied');
            }
            if ($support) {
                $context->activateSupport($store, $support, $token);
                // Log the attempt before any tenant connection or side effect.
                app(PlatformAudit::class)->record('support.request', $support, null,
                    ['store_id' => $store->id, 'method' => $request->method(), 'path' => $request->path(), 'read_only' => $support->read_only], $support->platform_user_id);
                if ($support->read_only && ! in_array($request->method().' '.$request->path(), ['POST api/me', 'GET api/app/settings'], true)) {
                    throw new TenantAccessDenied('support_read_only');
                }
            } else {
                $context->activate($store, $membership, $token);
            }
            Log::shareContext(['store_uuid' => $store->id, 'organization_uuid' => $store->organization_id,
                'platform_user_uuid' => $token->platform_user_id, 'support_session_uuid' => $support?->id]);
            app(TenantConnectionManager::class)->connect($context);
            $localUser = $support
                ? User::on($context->connectionName())->where('type', 'admin')->where('is_blocked', false)->orderBy('id')->first()
                : User::on($context->connectionName())->find($membership->tenant_user_id);
            if (! $localUser || $localUser->is_blocked
                || (! $support && ($membership->role === 'employee' ? $localUser->type !== 'employee' : $localUser->type !== 'admin'))
                || ($localUser->type === 'employee' && (! $localUser->employee || $localUser->employee->is_suspended))) {
                throw new TenantAccessDenied('tenant_user_unavailable');
            }
            if ($localUser->type === 'employee' && EmployeeAccountWorkspace::pending((int) $localUser->id)) {
                throw new TenantAccessDenied('employee_identity_sync_pending', 503);
            }
            if ($request->attributes->has('_employee_view')) {
                $localUser = app(\App\Services\Platform\EmployeeView::class)->apply($localUser, $request->attributes->get('_employee_view'), $request);
            }
            Log::shareContext(['tenant_user_id' => $localUser->id]);
            $localUser->withAccessToken($token);
            Auth::guard('sanctum')->setUser($localUser);
            Auth::shouldUse('sanctum');
            $request->setUserResolver(fn ($guard = null) => Auth::guard($guard ?: 'sanctum')->user());
            $token->forceFill(['last_used_at' => now()])->save();
            $response = match ($workspace) {
                'supermarket' => app(\App\Services\Platform\SupermarketWorkspace::class)->handle($request, $context),
                'restaurant' => app(\App\Services\Platform\RestaurantWorkspace::class)->handle($request, $context),
                default => app(EmployeeOperationsWorkspace::class)->handle($request, $next),
            };
            if ($request->isMethod('POST') && $request->path() === 'api/me'
                && $request->header('X-Store-Bootstrap') === '1' && ! $support
                && $response instanceof JsonResponse && $response->isSuccessful()
                && ($payload = $response->getData(true)) && ($payload['status'] ?? null) === 'success') {
                // These reads are available to the authenticated user on this same lease.
                $routes = config('platform.tenant_routes', []);
                if (in_array('GET api/app/settings', $routes, true)) {
                    $settings = app(\App\Http\Controllers\API\AppSettingsController::class)->show($request)->getData(true);
                    if (($settings['status'] ?? null) === 'success') {
                        $payload['app_settings'] = $settings;
                    }
                }
                if ($localUser->type === 'admin' && in_array('GET api/admin/ui-preferences', $routes, true)) {
                    $payload['ui_preferences'] = app(\App\Http\Controllers\API\AdminUiPreferencesController::class)->show($request)->getData(true);
                }
                $response->setData($payload);
            }
            app(EmployeePrivateMedia::class)->rewrite($response);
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
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $response = response()->json(['code' => 'tenant_resource_unavailable'], 404);
        } catch (\Throwable $error) {
            Log::warning('tenant.request_failed', ['exception_type' => class_basename($error),
                'connection_name' => $error instanceof \Illuminate\Database\QueryException ? $error->getConnectionName() : null,
                'exception_file' => basename($error->getFile()), 'exception_line' => $error->getLine(),
                'sql_state' => $error instanceof \PDOException ? ($error->errorInfo[0] ?? null) : null,
                'driver_code' => $error instanceof \PDOException ? ($error->errorInfo[1] ?? null) : null,
                'connection_failure' => TenantConnectionManager::failureKind($error)]);
            $response = response()->json(['code' => 'tenant_request_failed', 'message' => 'تعذر تنفيذ الطلب.'], 500);
        } finally {
            if ($support) {
                try {
                    app(PlatformAudit::class)->record('support.response', $support, null,
                        ['store_id' => $support->store_id, 'tenant_user_id' => isset($localUser) ? $localUser?->id : null,
                            'status' => isset($response) ? $response->getStatusCode() : 500], $support->platform_user_id);
                } catch (\Throwable) {
                    $response = response()->json(['code' => 'support_audit_unavailable'], 503);
                }
            }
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
        if ($support) {
            $meta = ['id' => $support->id, 'read_only' => $support->read_only, 'expires_at' => $support->expires_at->toIso8601String(),
                'banner' => $support->read_only ? 'جلسة دعم مؤقتة — للقراءة فقط' : 'جلسة دعم مؤقتة — التعديل مفعل'];
            $response->headers->set('X-Support-Session', $support->id);
            $response->headers->set('X-Support-Read-Only', $support->read_only ? 'true' : 'false');
            if ($response instanceof JsonResponse && is_array($data = $response->getData(true))) {
                $response->setData($data + ['_support' => $meta]);
            }
        }

        return $response;
    }

    private function authenticate(Request $request): StoreAccessToken
    {
        $bearer = (string) $request->bearerToken();
        if (str_contains($bearer, '.view.')) {
            [$bearer, $selector] = explode('.view.', $bearer, 2);
            $request->attributes->set('_employee_view', $selector);
        }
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
