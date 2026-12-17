<?php

namespace App\Services\Platform;

use App\Models\AttendaceQr;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Reuse legacy calculations, bounded by the authenticated tenant employee. */
final class EmployeeAttendanceWorkspace
{
    public function assertAdmin(Request $request): void
    {
        $context = app(TenantContext::class);
        if (! $context->active() || $context->support() || $request->user()?->type !== 'admin'
            || ! in_array($context->membership()->role, ['owner', 'manager'], true)) {
            throw new TenantAccessDenied('attendance_admin_required');
        }
    }

    public function generateQr(Request $request): JsonResponse
    {
        $this->assertQrManager($request);
        $record = AttendaceQr::create(['code_text' => 'rp:'.app(TenantContext::class)->store()->id.':'.Str::random(32), 'file_name' => '']);

        return response()->json(['status' => 'success', 'code_text' => $record->code_text,
            'qr_image_url' => null, 'created_at' => $record->created_at->toIso8601String()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function assertQrManager(Request $request, bool $readOnly = false): void
    {
        $context = app(TenantContext::class);
        if (! $context->active() || $context->support()) {
            throw new TenantAccessDenied('attendance_admin_required');
        }
        $user = $request->user();
        if ($user?->type === 'admin' && in_array($context->membership()->role, ['owner', 'manager'], true)) {
            return;
        }
        $permissions = $readOnly ? ['Employees Attendance Manage', 'Employees Attendance View'] : ['Employees Attendance Manage'];
        if ($user?->type === 'employee' && $context->membership()->role === 'employee'
            && $user->employee?->permissions()->whereHas('permission', fn ($query) => $query->whereIn('name_en', $permissions))->exists()) {
            return;
        }
        throw new TenantAccessDenied('attendance_admin_required');
    }

    public function presence(Request $request, Closure $process): mixed
    {
        $this->assertSelf($request);

        return DB::transaction(function () use ($process) {
            $response = $process();
            $payload = json_decode($response->getContent(), true);
            if (($payload['status'] ?? null) !== 'success') {
                throw new HttpResponseException($response);
            }

            return $response;
        });
    }

    public function assertSelf(Request $request, bool $allowAdminEmployeeView = false): void
    {
        $context = app(TenantContext::class);
        $user = $request->user();
        if (! $context->active() || $context->support() || ! $user || $user->type !== 'employee'
            || $user->is_blocked
            || ! $user->employee || $user->employee->is_suspended) {
            throw new TenantAccessDenied('employee_workspace_required');
        }
        $role = $context->membership()->role;
        $adminEmployeeView = $allowAdminEmployeeView && in_array($role, ['owner', 'manager'], true)
            && $request->attributes->has('_employee_view');
        if ($role !== 'employee' && ! $adminEmployeeView) {
            throw new TenantAccessDenied('employee_workspace_required');
        }
        foreach (['id', 'user_id', 'userId', 'UserId', 'employee_id', 'employeeId', 'tenant_user_id'] as $key) {
            if ($request->exists($key)) {
                throw new TenantAccessDenied('employee_selector_forbidden');
            }
        }
        foreach (['X-Employee-ID', 'X-User-ID'] as $key) {
            if ($request->hasHeader($key)) {
                throw new TenantAccessDenied('employee_selector_forbidden');
            }
        }
    }

    public function scan(Request $request, Closure $process): JsonResponse
    {
        $this->assertSelf($request);
        if (! Schema::hasTable('employee_attendance_requests')) {
            throw new TenantAccessDenied('employee_attendance_not_ready', 503);
        }
        $input = $request->validate(['qr_data' => ['required', 'string', 'max:512'], 'request_id' => ['required', 'uuid']]);
        $input['request_id'] = strtolower($input['request_id']);
        $user = $request->user();
        $fingerprint = hash('sha256', $input['qr_data']);

        // TenantRuntime holds the store operation lock through this transaction.
        return DB::transaction(function () use ($input, $user, $fingerprint, $process) {
            $requests = DB::table('employee_attendance_requests');
            $previous = (clone $requests)->where('id', $input['request_id'])->lockForUpdate()->first();
            if ($previous) {
                if ((int) $previous->user_id !== (int) $user->id
                    || (int) $previous->employee_id !== (int) $user->employee->id || ! hash_equals($previous->qr_hash, $fingerprint)) {
                    throw new TenantAccessDenied('attendance_request_conflict', 409);
                }

                return response()->json(json_decode($previous->response_data, true, flags: JSON_THROW_ON_ERROR));
            }
            $response = $process();
            if (! $response instanceof JsonResponse) {
                throw new HttpResponseException($response);
            }
            $payload = $response->getData(true);
            if ($response->getStatusCode() !== 200 || ($payload['status'] ?? null) !== 'success') {
                // Legacy controllers may catch SQL errors and return HTTP 200.
                // Preserve their response, but never commit a partial scan.
                unset($payload['error']);
                throw new HttpResponseException(response()->json($payload, $response->getStatusCode()));
            }
            $payload += ['request_id' => $input['request_id'], 'user_id' => $user->id, 'employee_id' => $user->employee->id];
            $requests->insert(['id' => $input['request_id'], 'user_id' => $user->id, 'employee_id' => $user->employee->id, 'qr_hash' => $fingerprint,
                'response_data' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return response()->json($payload);
        });
    }
}
