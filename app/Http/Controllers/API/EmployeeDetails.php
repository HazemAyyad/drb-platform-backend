<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\EmployeeDetailResource;
use App\Mail\NewEmployeeAccountMail;
use App\Models\AppSetting;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceAdjustment;
use App\Models\EmployeeAttendanceScan;
use App\Support\AttendanceScanPresenter;
use App\Models\Box;
use App\Support\EmployeeAttendanceToday;
use App\Models\EmployeeDetail;
use App\Models\EmployeeWifiPresenceLog;
use App\Models\EmployeeOrder;
use App\Models\Expense;
use App\Models\EmployeePermission;
use App\Models\FingerprintRawLog;
use App\Models\Permission;
use App\Models\User;
use App\Services\AttendanceSalaryService;
use App\Services\EmployeePointsService;
use App\Services\FingerprintAttendanceProcessor;
use App\Services\ExpenseBoxAccessService;
use App\Services\PayrollService;
use App\Services\MediaUploadService;
use ArPHP\I18N\Arabic;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeDetails extends Controller
{
    private const GRANT_POLICY_ADMIN_ONLY = 'admin_only';
    private const GRANT_POLICY_PERMISSIONS_MANAGE = 'permissions_manage';

    private function normalizeEmployeePhone(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', (string) $value);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        $dialCode = '+972';
        if (str_starts_with($digits, '972')) {
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '970')) {
            $dialCode = '+970';
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 9
            ? $dialCode.' '.$digits
            : trim((string) $value);
    }

    /**
     * @return string[]
     */
    private function normalizeWeeklyDaysOff($value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $allowed = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $out = [];
        foreach ($value as $v) {
            if (! is_string($v)) {
                continue;
            }
            $day = strtolower(trim($v));
            if (in_array($day, $allowed, true)) {
                $out[] = $day;
            }
        }

        return array_values(array_unique($out));
    }

    private function applyEmptyWeeklyDaysOffMarker(Request $request): void
    {
        if ($request->boolean('weekly_days_off_empty')) {
            $request->merge(['weekly_days_off' => []]);
        }
    }

    /**
     * Permissions that only admins may grant/revoke. Employees who can manage
     * the employee section should not be able to expose these sensitive areas.
     *
     * @return string[]
     */
    private function adminOnlyGrantablePermissionNames(): array
    {
        return [
            'Debts',
            'Boxes Section',
            'Special Tasks',
            'Checks',
            'Delete Purchase Invoices',
        ];
    }

    private function permissionsGrantPolicyColumnExists(): bool
    {
        return Schema::hasColumn('permissions', 'grant_policy');
    }

    /**
     * @return int[]
     */
    private function adminOnlyGrantablePermissionIds(): array
    {
        $query = Permission::query();

        if ($this->permissionsGrantPolicyColumnExists()) {
            $query->where(function ($q) {
                $q->where('grant_policy', self::GRANT_POLICY_ADMIN_ONLY)
                    ->orWhere(function ($fallback) {
                        $fallback
                            ->whereNull('grant_policy')
                            ->whereIn('name_en', $this->adminOnlyGrantablePermissionNames());
                    });
            });
        } else {
            $query->whereIn('name_en', $this->adminOnlyGrantablePermissionNames());
        }

        return $query->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function permissionGrantPolicy(Permission $permission): string
    {
        if ($this->permissionsGrantPolicyColumnExists() &&
            is_string($permission->grant_policy) &&
            $permission->grant_policy !== '') {
            return $permission->grant_policy;
        }

        return in_array($permission->name_en, $this->adminOnlyGrantablePermissionNames(), true)
            ? self::GRANT_POLICY_ADMIN_ONLY
            : self::GRANT_POLICY_PERMISSIONS_MANAGE;
    }

    private function permissionIsAdminOnlyGrantable(Permission $permission): bool
    {
        return $this->permissionGrantPolicy($permission) === self::GRANT_POLICY_ADMIN_ONLY;
    }

    private function permissionGroupKey(?string $nameEn): string
    {
        return match ($nameEn) {
            'Sales', 'Sales Daily Close Review', 'Sales Cancel Closed Review',
            'Sales Settings', 'Delivery Company Accounts' => 'sales',
            'Stock', 'Purchasing Section', 'Cost Price', 'Stock Inventory Settings', 'Product Quick Edit',
            'View Inventory Cost', 'Adjust Stock', 'Adjust Inventory Cost', 'Manage Purchases',
            'Delete Purchase Invoices' => 'stock',
            'Employees Section', 'Employee Impersonation',
            'Employees View', 'Employees Create', 'Employees Edit Basic', 'Employees Delete',
            'Employees Password Manage',
            'Employees Permissions View', 'Employees Permissions Manage',
            'Employees Financial View', 'Employees Salary Pay',
            'Employees Points View', 'Employees Points Manage',
            'Employees Attendance View', 'Employees Attendance Manage',
            'Employees Logs View', 'Employees Orders Manage',
            'Employees Fingerprint Manage', 'Employees Rewards Rules Manage' => 'employees',
            'Employee Tasks', 'Edit Employee Task', 'Clone Employee Task' => 'employee_tasks',
            'Special Tasks' => 'special_tasks',
            'Debts', 'Boxes Section', 'Expenses and Financial Affairs', 'Daily Boxes' => 'financial',
            'Financial Expenses View', 'Financial Expenses Create', 'Financial Expenses Edit',
            'Financial Expenses Reports', 'Financial Destructions View', 'Financial Destructions Manage',
            'Financial Assets View', 'Financial Assets Manage', 'Financial Assets Delete',
            'Financial Assets Depreciate', 'Financial Assets Reports',
            'Financial Official Papers View', 'Financial Official Papers Manage',
            'Financial Official Papers Delete' => 'financial',
            'Checks', 'Checks Incoming View', 'Checks Outgoing View',
            'Checks Incoming Create', 'Checks Outgoing Create' => 'checks',
            'Maintenance', 'Maintenance Services Settings' => 'maintenance',
            'Messages Section', 'Social Center WhatsApp', 'Social Center Facebook',
            'Social Center Instagram', 'Technical Support', 'Online Store Support',
            'Notification Center Manage' => 'communication',
            'Smart Home' => 'smart_home',
            default => 'general',
        };
    }

    private function permissionGroupName(string $groupKey): string
    {
        return match ($groupKey) {
            'sales' => 'المبيعات',
            'stock' => 'المخزون والمشتريات',
            'employees' => 'الموظفين',
            'employee_tasks' => 'مهام الموظفين',
            'special_tasks' => 'المهام الخاصة',
            'financial' => 'المالية والصناديق',
            'checks' => 'الشيكات',
            'maintenance' => 'الصيانة',
            'communication' => 'التواصل والدعم',
            'smart_home' => 'المنزل الذكي',
            default => 'إعدادات عامة',
        };
    }

    private function formatSystemPermission(Permission $permission): array
    {
        $groupKey = $this->permissionGroupKey($permission->name_en);

        return [
            'id' => (int) $permission->id,
            'name' => $permission->name,
            'name_en' => $permission->name_en,
            'permission_id' => (int) $permission->id,
            'permission_name' => $permission->name,
            'permission_name_en' => $permission->name_en,
            'group_key' => $groupKey,
            'group_name' => $this->permissionGroupName($groupKey),
            'grant_policy' => $this->permissionGrantPolicy($permission),
            'admin_only' => $this->permissionIsAdminOnlyGrantable($permission),
        ];
    }

    /**
     * @param array<int|string> $permissionIds
     * @return int[]
     */
    private function normalizePermissionIds(array $permissionIds): array
    {
        $ids = collect($permissionIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique();
        $socialIds = Permission::query()
            ->whereIn('name_en', [
                'Messages Section',
                'Social Center WhatsApp',
                'Social Center Facebook',
                'Social Center Instagram',
            ])
            ->pluck('id', 'name_en');
        $channelIds = collect([
            $socialIds['Social Center WhatsApp'] ?? null,
            $socialIds['Social Center Facebook'] ?? null,
            $socialIds['Social Center Instagram'] ?? null,
        ])->filter();
        if ($ids->intersect($channelIds)->isNotEmpty() && isset($socialIds['Messages Section'])) {
            $ids->push((int) $socialIds['Messages Section']);
        }

        return $ids->unique()->values()->all();
    }

    /**
     * @param array<int|string> $boxIds
     * @return int[]
     */
    private function normalizeBoxIds(array $boxIds): array
    {
        return collect($boxIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function employeeVisibleBoxesTableExists(): bool
    {
        return Schema::hasTable('employee_visible_boxes');
    }

    /**
     * @return string[]
     */
    private function dailyBoxTypes(): array
    {
        return array_values(array_filter([
            config('sales_daily.box_type', 'daily_sales'),
            config('maintenance_daily.box_type', 'daily_maintenance'),
        ]));
    }

    private function scopeRegularBoxes($query)
    {
        $dailyTypes = $this->dailyBoxTypes();

        return $query->where(function ($q) use ($dailyTypes) {
            $q->whereNull('type')->orWhereNotIn('type', $dailyTypes);
        });
    }

    private function scopeAssignableBoxes($query)
    {
        return $this->scopeRegularBoxes($query)
            ->where('is_shown', 1);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function visibleBoxesPayload(): array
    {
        if (! Schema::hasTable('boxes')) {
            return [];
        }

        return $this->scopeAssignableBoxes(Box::query())
            ->orderBy('name')
            ->get(['id', 'name', 'total', 'is_shown', 'currency', 'type'])
            ->map(fn (Box $box) => [
                'box_id' => (int) $box->id,
                'box_name' => $box->name,
                'total_balance' => $box->total,
                'is_shown' => $box->is_shown,
                'currency' => $box->currency,
                'type' => $box->type,
            ])
            ->values()
            ->all();
    }

    /**
     * @param int[] $boxIds
     */
    private function syncEmployeeVisibleBoxes(EmployeeDetail $employee, array $boxIds): void
    {
        if (! $this->employeeVisibleBoxesTableExists()) {
            Log::debug('employee.visible_boxes.sync_skipped_missing_table', [
                'employee_id' => $employee->id,
                'requested_box_ids' => $boxIds,
            ]);
            return;
        }

        $existingIds = $employee->visibleBoxes()
            ->pluck('boxes.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $boxIds = $this->scopeAssignableBoxes(Box::query())
            ->whereIn('id', $boxIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        Log::debug('employee.visible_boxes.sync', [
            'employee_id' => $employee->id,
            'existing_box_ids' => $existingIds,
            'requested_box_ids' => $boxIds,
        ]);

        $employee->visibleBoxes()->sync($boxIds);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function employeeVisibleBoxesPayload(EmployeeDetail $employee): array
    {
        if (! $this->employeeVisibleBoxesTableExists()) {
            return [];
        }

        return $this->scopeAssignableBoxes($employee->visibleBoxes())
            ->orderBy('name')
            ->get(['boxes.id', 'name', 'total', 'is_shown', 'currency', 'type'])
            ->map(fn (Box $box) => [
                'box_id' => (int) $box->id,
                'box_name' => $box->name,
                'total_balance' => $box->total,
                'is_shown' => $box->is_shown,
                'currency' => $box->currency,
                'type' => $box->type,
            ])
            ->values()
            ->all();
    }

    /**
     * @param int[] $requestedPermissionIds
     * @param int[] $existingPermissionIds
     * @return int[]
     */
    private function allowedPermissionIdsForActor(Request $request, EmployeeDetail $employee, array $requestedPermissionIds, array $existingPermissionIds): array
    {
        $actor = $request->user();
        if (! $actor || $actor->type === 'admin') {
            return $requestedPermissionIds;
        }

        if (! $this->actorCanManageEmployeePermissions($request)) {
            return $existingPermissionIds;
        }

        $actorEmployeeId = (int) optional($actor->employee)->id;
        if ($actor->type === 'employee' && $actorEmployeeId === (int) $employee->id) {
            return $existingPermissionIds;
        }

        $editableIds = $this->delegablePermissionIdsForActor($request);
        $preservedIds = array_values(array_diff($existingPermissionIds, $editableIds));
        $editableRequestedIds = array_values(array_intersect($requestedPermissionIds, $editableIds));

        return array_values(array_unique(array_merge($editableRequestedIds, $preservedIds)));
    }

    /** @return int[] */
    private function delegablePermissionIdsForActor(Request $request): array
    {
        $actor = $request->user();
        if (! $actor) {
            return [];
        }
        if ($actor->type === 'admin') {
            return Permission::query()
                ->where('name_en', '!=', 'Expenses and Financial Affairs')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        if (! $this->actorCanManageEmployeePermissions($request) || ! $actor->employee) {
            return [];
        }

        return $actor->employee->permissions()
            ->whereHas('permission', function ($query) {
                $query->where('name_en', '!=', 'Expenses and Financial Affairs');
                if ($this->permissionsGrantPolicyColumnExists()) {
                    $query->where(function ($policy) {
                        $policy->whereNull('grant_policy')
                            ->orWhere('grant_policy', '!=', self::GRANT_POLICY_ADMIN_ONLY);
                    });
                } else {
                    $query->whereNotIn('name_en', $this->adminOnlyGrantablePermissionNames());
                }
            })
            ->pluck('permission_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function actorCanManageEmployeePermissions(Request $request): bool
    {
        $actor = $request->user();
        if (! $actor) {
            return false;
        }

        if ($actor->type === 'admin') {
            return true;
        }

        return (bool) ($actor->employee?->can_delegate_permissions ?? false);
    }

    private function actorCanViewEmployeePermissions(Request $request): bool
    {
        $actor = $request->user();
        if (! $actor) {
            return false;
        }

        if ($actor->type === 'admin') {
            return true;
        }

        return (bool) $actor->employee?->permissions()
            ->whereHas('permission', fn ($q) => $q->whereIn('name_en', [
                'Employees Permissions View',
                'Employees Permissions Manage',
            ]))
            ->exists() || (bool) ($actor->employee?->can_delegate_permissions ?? false);
    }

    private function actorCanManageEmployeeFingerprint(Request $request): bool
    {
        $actor = $request->user();
        if (! $actor) {
            return false;
        }

        if ($actor->type === 'admin') {
            return true;
        }

        return (bool) $actor->employee?->permissions()
            ->whereHas('permission', fn ($q) => $q->where('name_en', 'Employees Fingerprint Manage'))
            ->exists();
    }

    private function normalizeDeviceUserId(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : $s;
    }

    private function uniqueActiveUserEmailRule(?int $ignoreUserId = null): \Illuminate\Validation\Rules\Unique
    {
        $rule = Rule::unique('users', 'email')->where(fn ($query) => $query->whereNull('deleted_at'));

        return $ignoreUserId !== null ? $rule->ignore($ignoreUserId) : $rule;
    }

    private function uniqueActiveUserPhoneRule(?int $ignoreUserId = null): \Illuminate\Validation\Rules\Unique
    {
        $rule = Rule::unique('users', 'phone')->where(fn ($query) => $query->whereNull('deleted_at'));

        return $ignoreUserId !== null ? $rule->ignore($ignoreUserId) : $rule;
    }

    private function uniqueActiveEmployeeDeviceUserIdRule(?int $ignoreEmployeeId = null): \Illuminate\Validation\Rules\Unique
    {
        $rule = Rule::unique('employee_details', 'device_user_id')
            ->where(fn ($query) => $query->whereNull('deleted_at')->whereNotNull('device_user_id'));

        return $ignoreEmployeeId !== null ? $rule->ignore($ignoreEmployeeId) : $rule;
    }

    private function prefixedUniqueValue(string $prefix, string $value, int $maxLength): string
    {
        $combined = $prefix.$value;

        if (strlen($combined) <= $maxLength) {
            return $combined;
        }

        $keep = max(1, $maxLength - strlen($prefix));

        return $prefix.substr($value, 0, $keep);
    }

    private function releaseUserUniqueFieldsForSoftDelete(User $user): void
    {
        $stamp = (string) now()->timestamp;
        $prefix = "deleted.{$user->id}.{$stamp}.";
        $dirty = false;

        if (is_string($user->email) && $user->email !== '' && ! str_starts_with($user->email, 'deleted.')) {
            $user->email = $this->prefixedUniqueValue($prefix, $user->email, 255);
            $dirty = true;
        }

        if (is_string($user->phone) && $user->phone !== '' && ! str_starts_with($user->phone, 'deleted.')) {
            $user->phone = $this->prefixedUniqueValue($prefix, $user->phone, 32);
            $dirty = true;
        }

        if ($dirty) {
            $user->save();
        }
    }

    private function releaseEmployeeUniqueFieldsForSoftDelete(EmployeeDetail $employee): void
    {
        if (! is_string($employee->device_user_id) || trim($employee->device_user_id) === '') {
            return;
        }

        if (str_starts_with($employee->device_user_id, 'deleted.')) {
            return;
        }

        $stamp = (string) now()->timestamp;
        $prefix = "deleted.{$employee->id}.{$stamp}.";
        $employee->device_user_id = $this->prefixedUniqueValue(
            $prefix,
            $employee->device_user_id,
            120
        );
        $employee->save();
    }

    private function scrubSoftDeletedUserConflicts(string $email, ?string $phone): void
    {
        $users = User::onlyTrashed()
            ->where(function ($query) use ($email, $phone) {
                $query->where('email', $email);
                if ($phone !== null && $phone !== '') {
                    $query->orWhere('phone', $phone);
                }
            })
            ->get();

        foreach ($users as $user) {
            $this->releaseUserUniqueFieldsForSoftDelete($user);
        }
    }

    private function scrubSoftDeletedDeviceUserIdConflict(?string $deviceUserId): void
    {
        $deviceUserId = $this->normalizeDeviceUserId($deviceUserId);
        if ($deviceUserId === null) {
            return;
        }

        $employees = EmployeeDetail::onlyTrashed()
            ->where('device_user_id', $deviceUserId)
            ->get();

        foreach ($employees as $employee) {
            $this->releaseEmployeeUniqueFieldsForSoftDelete($employee);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAttendanceDayFinancialFields(?EmployeeAttendance $legacyAttendance, EmployeeDetail $employee, ?int $overriddenWorkedMinutes = null): array
    {
        /** @var AttendanceSalaryService $salaryService */
        $salaryService = app(AttendanceSalaryService::class);

        $contractRequiredMinutes = ($salaryService->calculateDailyOvertime($employee, 0))['required_minutes'];

        $workedMinutes = 0;
        if ($legacyAttendance !== null) {
            $workedMinutes = (int) ($legacyAttendance->worked_minutes ?? 0);
        }
        if ($overriddenWorkedMinutes !== null) {
            $workedMinutes = max(0, (int) $overriddenWorkedMinutes);
        }

        $requiredMinutes = $contractRequiredMinutes;
        $normalMinutes = 0;
        $overtimeMinutes = 0;

        // Prefer persisted snapshots when present; otherwise synthesize split from scans/totals live.
        if ($legacyAttendance && $overriddenWorkedMinutes === null && $legacyAttendance->normal_minutes !== null && $legacyAttendance->overtime_minutes !== null) {
            if ($legacyAttendance->required_minutes !== null && $legacyAttendance->required_minutes > 0) {
                $requiredMinutes = (int) $legacyAttendance->required_minutes;
            }
            $normalMinutes = (int) ($legacyAttendance->normal_minutes ?? 0);
            $overtimeMinutes = (int) ($legacyAttendance->overtime_minutes ?? 0);
        } else {
            $derived = $salaryService->calculateDailyOvertime($employee, (int) $workedMinutes);
            $requiredMinutes = (int) $derived['required_minutes'];
            $normalMinutes = (int) $derived['normal_minutes'];
            $overtimeMinutes = (int) $derived['overtime_minutes'];
        }

        $salary = $salaryService->calculateSalary($employee, (int) $normalMinutes, (int) $overtimeMinutes);

        return [
            'worked_hours' => $salaryService->formatHours((int) $workedMinutes),
            'worked_duration' => $salaryService->formatDuration((int) $workedMinutes),
            'worked_minutes_value' => (int) $workedMinutes,
            'required_minutes_value' => (int) $requiredMinutes,
            'normal_minutes_value' => (int) $normalMinutes,
            'overtime_minutes_value' => (int) $overtimeMinutes,
            'required_hours' => $salaryService->formatHours((int) $requiredMinutes),
            'normal_hours' => $salaryService->formatHours((int) $normalMinutes),
            'overtime_hours' => $salaryService->formatHours((int) $overtimeMinutes),
            'normal_salary' => number_format((float) $salary['normal_salary'], 2, '.', ''),
            'overtime_salary' => number_format((float) $salary['overtime_salary'], 2, '.', ''),
            'total_salary' => number_format((float) $salary['total_salary'], 2, '.', ''),
        ];
    }


    

    private function normalizeWifiSsid(?string $ssid): ?string
    {
        if ($ssid === null) {
            return null;
        }

        $ssid = trim($ssid);
        if ($ssid === '') {
            return null;
        }

        return trim($ssid, "\"'");
    }

    private function allowedWifiSsids(): array
    {
        $raw = AppSetting::get(
            AppSetting::KEY_EMPLOYEE_ALLOWED_WIFI_SSIDS,
            config('platform.mode') === 'platform' ? '' : implode(',', config('employee_wifi.allowed_ssids', []))
        );

        return collect(preg_split('/[\r\n,]+/', (string) $raw) ?: [])
            ->map(fn ($ssid) => $this->normalizeWifiSsid((string) $ssid))
            ->filter()
            ->map(fn ($ssid) => strtolower($ssid))
            ->unique()
            ->values()
            ->all();
    }

    private function employeeWifiStatus(EmployeeDetail $employee): array
    {
        $updatedAt = $employee->wifi_status_updated_at;
        $timeout = max(30, (int) config('employee_wifi.presence_timeout_seconds', 120));
        $fresh = $updatedAt !== null && Carbon::parse($updatedAt)->greaterThanOrEqualTo(
            Carbon::now()->subSeconds($timeout)
        );
        $allowedWifi = (bool) $employee->wifi_connected && $fresh;
        $networkConnected = (bool) ($employee->network_connected ?? false) && $fresh;
        $state = $allowedWifi ? 'green' : ($networkConnected ? 'orange' : 'red');
        $connectionType = $fresh ? ($employee->wifi_connection_type ?? null) : 'none';

        return [
            'connected' => $allowedWifi,
            'network_connected' => $networkConnected,
            'state' => $state,
            'ssid' => $employee->wifi_ssid,
            'connection_type' => $connectionType,
            'display_name' => $this->wifiPresenceDisplayName(
                $employee->wifi_ssid,
                $state,
                $connectionType,
                $networkConnected
            ),
            'label' => $this->wifiPresenceLabel($state, $connectionType, $employee->wifi_ssid),
            'updated_at' => $updatedAt?->toIso8601String(),
            'stale' => ! $fresh,
        ];
    }

    private function normalizeWifiConnectionType(?string $type, ?string $ssid, bool $networkConnected): string
    {
        $type = strtolower(trim((string) $type));
        if (in_array($type, ['wifi', 'mobile', 'none'], true)) {
            return $type;
        }

        if (! $networkConnected) {
            return 'none';
        }

        return $ssid !== null ? 'wifi' : 'unknown';
    }

    private function wifiPresenceLabel(string $state, ?string $connectionType, ?string $ssid): string
    {
        if ($state === 'green') {
            return 'شبكة مسموحة';
        }

        if ($connectionType === 'mobile') {
            return 'بيانات الهاتف';
        }

        if ($connectionType === 'wifi' && ($ssid === null || trim($ssid) === '')) {
            return 'واي فاي بدون اسم';
        }

        return $state === 'orange' ? 'شبكة أخرى' : 'بدون إنترنت';
    }

    private function wifiPresenceDisplayName(?string $ssid, string $state, ?string $connectionType, bool $networkConnected): string
    {
        if ($ssid !== null && trim($ssid) !== '') {
            return $ssid;
        }

        if ($connectionType === 'mobile') {
            return 'بيانات الهاتف';
        }

        if ($networkConnected && $connectionType === 'wifi') {
            return 'واي فاي بدون اسم';
        }

        return $state === 'red' ? 'بدون إنترنت' : 'اتصال بدون اسم';
    }

    private function wifiPresenceState(bool $allowedWifi, bool $networkConnected): string
    {
        return $allowedWifi ? 'green' : ($networkConnected ? 'orange' : 'red');
    }

    private function syncWifiPresenceLog(
        EmployeeDetail $employee,
        ?string $ssid,
        bool $allowedWifi,
        bool $networkConnected,
        string $connectionType,
        Carbon $reportedAt
    ): void {
        if (! Schema::hasTable('employee_wifi_presence_logs')) {
            return;
        }

        $state = $this->wifiPresenceState($allowedWifi, $networkConnected);
        $hasConnectionTypeColumn = Schema::hasColumn('employee_wifi_presence_logs', 'connection_type');
        $timeout = max(30, (int) config('employee_wifi.presence_timeout_seconds', 120));
        $open = EmployeeWifiPresenceLog::query()
            ->where('employee_detail_id', $employee->id)
            ->whereNull('ended_at')
            ->latest('started_at')
            ->first();
        $lastSeen = $open?->last_seen_at;
        $expired = $lastSeen !== null
            && Carbon::parse($lastSeen)->lt($reportedAt->copy()->subSeconds($timeout));

        $sameSession = $open
            && ! $expired
            && (string) ($open->ssid ?? '') === (string) ($ssid ?? '')
            && (bool) $open->wifi_connected === $allowedWifi
            && (bool) $open->network_connected === $networkConnected
            && (! $hasConnectionTypeColumn || (string) ($open->connection_type ?? '') === $connectionType)
            && $open->state === $state;

        if ($sameSession) {
            $startedAt = $open->started_at ?: $reportedAt;
            $open->update([
                'last_seen_at' => $reportedAt,
                'duration_seconds' => max(0, (int) ($startedAt->diffInSeconds($reportedAt, true))),
            ]);
            return;
        }

        if ($open) {
            $endAt = $open->last_seen_at ?: $reportedAt;
            $startedAt = $open->started_at ?: $endAt;
            $open->update([
                'ended_at' => $endAt,
                'duration_seconds' => max(0, (int) ($startedAt->diffInSeconds($endAt, true))),
            ]);
        }

        $createData = [
            'employee_detail_id' => $employee->id,
            'user_id' => $employee->user_id,
            'ssid' => $ssid,
            'wifi_connected' => $allowedWifi,
            'network_connected' => $networkConnected,
            'state' => $state,
            'started_at' => $reportedAt,
            'last_seen_at' => $reportedAt,
            'duration_seconds' => 0,
        ];
        if ($hasConnectionTypeColumn) {
            $createData['connection_type'] = $connectionType;
        }

        EmployeeWifiPresenceLog::create($createData);
    }

    public function updateWifiPresence(Request $request)
    {
        if (config('platform.mode') === 'platform') {
            return app(\App\Services\Platform\EmployeeAttendanceWorkspace::class)->presence($request,
                fn () => $this->processEmployeeWifiPresence($request));
        }
        return $this->processEmployeeWifiPresence($request);
    }

    private function processEmployeeWifiPresence(Request $request)
    {
        try {
            $data = $request->validate([
                'ssid' => ['nullable', 'string', 'max:255'],
                'connected' => ['required', 'boolean'],
                'network_connected' => ['nullable', 'boolean'],
                'connection_type' => ['nullable', Rule::in(['wifi', 'mobile', 'none', 'unknown'])],
            ]);

            $user = $request->user();
            $tokenName = (string) ($user?->currentAccessToken()?->name ?? '');
            if (str_starts_with($tokenName, 'impersonation-')) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'skipped_impersonation',
                ], 200);
            }

            $employee = $user?->employee;
            if (! $employee) {
                return response()->json([
                    'status' => 'error',
                    'message' => __('messages.employee_not_found'),
                ], 200);
            }

            $ssid = $this->normalizeWifiSsid($data['ssid'] ?? null);
            $allowed = $this->allowedWifiSsids();
            $matchesAllowed = $ssid !== null
                && in_array(strtolower($ssid), $allowed, true);
            $networkConnected = (bool) ($data['network_connected'] ?? $data['connected']);
            $connectionType = $this->normalizeWifiConnectionType(
                $data['connection_type'] ?? null,
                $ssid,
                $networkConnected
            );
            $allowedWifi = (bool) $data['connected'] && $matchesAllowed;
            $reportedAt = Carbon::now();

            $updates = [
                'wifi_ssid' => $ssid,
                'wifi_connected' => $allowedWifi,
                'wifi_status_updated_at' => $reportedAt,
            ];
            if (Schema::hasColumn('employee_details', 'network_connected')) {
                $updates['network_connected'] = $networkConnected;
            }
            if (Schema::hasColumn('employee_details', 'wifi_connection_type')) {
                $updates['wifi_connection_type'] = $connectionType;
            }

            $employee->update($updates);
            $this->syncWifiPresenceLog($employee, $ssid, $allowedWifi, $networkConnected, $connectionType, $reportedAt);

            $employee->refresh();

            return response()->json([
                'status' => 'success',
                'wifi_status' => $this->employeeWifiStatus($employee),
            ], 200);
        } catch (ValidationException $e) {
            return response(['status' => 'error', 'message' => __('messages.validation_failed'), 'errors' => $e->errors()], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        }
    }

    public function wifiPresenceHistory(Request $request)
    {
        try {
            $data = $request->validate([
                'employee_id' => ['nullable', 'integer', 'exists:employee_details,id'],
                'ssid' => ['nullable', 'string', 'max:255'],
                'state' => ['nullable', Rule::in(['green', 'orange', 'red'])],
                'from_date' => ['nullable', 'date'],
                'to_date' => ['nullable', 'date'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            ]);

            $limit = (int) ($data['limit'] ?? 100);
            $query = EmployeeWifiPresenceLog::query()
                ->with('user:id,name')
                ->latest('started_at')
                ->latest('id');

            if (! empty($data['employee_id'])) {
                $query->where('employee_detail_id', (int) $data['employee_id']);
            }
            if (! empty($data['ssid'])) {
                $query->where('ssid', 'like', '%'.$data['ssid'].'%');
            }
            if (! empty($data['state'])) {
                $query->where('state', $data['state']);
            }
            if (! empty($data['from_date'])) {
                $query->where('started_at', '>=', Carbon::parse($data['from_date'])->startOfDay());
            }
            if (! empty($data['to_date'])) {
                $query->where('started_at', '<=', Carbon::parse($data['to_date'])->endOfDay());
            }

            $logs = $query->limit($limit)->get()->map(function ($log) {
                $durationSeconds = (int) $log->duration_seconds;
                if ($log->ended_at === null && $log->started_at !== null) {
                    $durationSeconds = max(0, (int) ($log->started_at->diffInSeconds(Carbon::now(), true)));
                }

                return [
                    'id' => (int) $log->id,
                    'employee_id' => (int) $log->employee_detail_id,
                    'employee_name' => $log->user?->name,
                    'ssid' => $log->ssid,
                    'wifi_connected' => (bool) $log->wifi_connected,
                    'network_connected' => (bool) $log->network_connected,
                    'connection_type' => $log->connection_type,
                    'state' => $log->state,
                    'display_name' => $this->wifiPresenceDisplayName(
                        $log->ssid,
                        $log->state,
                        $log->connection_type,
                        (bool) $log->network_connected
                    ),
                    'label' => $this->wifiPresenceLabel($log->state, $log->connection_type, $log->ssid),
                    'started_at' => $log->started_at?->toIso8601String(),
                    'ended_at' => $log->ended_at?->toIso8601String(),
                    'last_seen_at' => $log->last_seen_at?->toIso8601String(),
                    'duration_seconds' => $durationSeconds,
                ];
            });

            $current = $this->employeesList()->getData(true)['employees'] ?? [];
            if (! empty($data['employee_id'])) {
                $employeeId = (int) $data['employee_id'];
                $current = collect($current)
                    ->filter(fn ($employee) => (int) ($employee['id'] ?? 0) === $employeeId)
                    ->values()
                    ->all();
            }

            return response()->json([
                'status' => 'success',
                'current' => $current,
                'logs' => $logs,
            ], 200);
        } catch (ValidationException $e) {
            return response(['status' => 'error', 'message' => __('messages.validation_failed'), 'errors' => $e->errors()], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        }
    }

     public function employeesList()
    {
        try {
            $select = ['id', 'hour_work_price', 'user_id','employee_img', 'start_work_time'];
            if (Schema::hasColumn('employee_details', 'is_suspended')) {
                $select[] = 'is_suspended';
                $select[] = 'suspended_at';
                $select[] = 'suspension_reason';
            }
            if (Schema::hasColumn('employee_details', 'wifi_ssid')) {
                $select[] = 'wifi_ssid';
            }
            if (Schema::hasColumn('employee_details', 'wifi_connected')) {
                $select[] = 'wifi_connected';
            }
            if (Schema::hasColumn('employee_details', 'network_connected')) {
                $select[] = 'network_connected';
            }
            if (Schema::hasColumn('employee_details', 'wifi_connection_type')) {
                $select[] = 'wifi_connection_type';
            }
            if (Schema::hasColumn('employee_details', 'wifi_status_updated_at')) {
                $select[] = 'wifi_status_updated_at';
            }

            $query = EmployeeDetail::with('user:id,name');
            if (Schema::hasColumn('employee_details', 'is_suspended')) {
                $query->where('is_suspended', false);
            }

            $employees = $query->orderBy('created_at', 'desc')->get($select);

            $formatted = $this->formatEmployeeList($employees);

            return response()->json(['status' => 'success',
             'employees' => $formatted,

             ]
             , 200);
        } catch (QueryException $e) {
            return response(['status' => 'error', 'message' => __('messages.retrieve_data_error')], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        }
    }

    public function suspendedEmployeesList()
    {
        try {
            $select = ['id', 'hour_work_price', 'user_id','employee_img', 'start_work_time'];
            foreach (['is_suspended', 'suspended_at', 'suspension_reason'] as $column) {
                if (Schema::hasColumn('employee_details', $column)) {
                    $select[] = $column;
                }
            }
            foreach (['wifi_ssid', 'wifi_connected', 'network_connected', 'wifi_connection_type', 'wifi_status_updated_at'] as $column) {
                if (Schema::hasColumn('employee_details', $column)) {
                    $select[] = $column;
                }
            }

            $query = EmployeeDetail::with('user:id,name');
            if (Schema::hasColumn('employee_details', 'is_suspended')) {
                $query->where('is_suspended', true);
            } else {
                return response()->json([
                    'status' => 'success',
                    'employees' => [],
                ], 200);
            }

            return response()->json([
                'status' => 'success',
                'employees' => $this->formatEmployeeList($query->orderByDesc('suspended_at')->orderByDesc('created_at')->get($select)),
            ], 200);
        } catch (QueryException $e) {
            return response(['status' => 'error', 'message' => __('messages.retrieve_data_error')], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        }
    }

    private function formatEmployeeList($employees)
    {
        $now = Carbon::now();
        $pointsService = app(EmployeePointsService::class);
        $summaries = $pointsService->getMonthlySummaryMany(
            $employees->pluck('id')->all(),
            (int) $now->year,
            (int) $now->month,
        );

        return $employees->map(function ($employee) use ($summaries) {
            $statuses = $this->getAttendanceStatuses($employee->id, $employee->start_work_time);
            $summary = $summaries[$employee->id] ?? [
                'earned_points' => 0,
                'deducted_points' => 0,
                'net_points' => 0,
                'reward_amount' => 0.0,
                'reward_rule_id' => null,
                'reward_status_label' => null,
                'reward_status_color' => null,
            ];

            return [
                'id' => $employee->id,
                'user_id' => $employee->user_id,
                'employee_name' => $employee->user?->name,
                'hour_work_price' => $employee->hour_work_price,
                'points' => (string) $summary['net_points'],
                'points_summary' => [
                    'earned_points' => (int) $summary['earned_points'],
                    'deducted_points' => (int) $summary['deducted_points'],
                    'net_points' => (int) $summary['net_points'],
                    'reward_amount' => number_format((float) $summary['reward_amount'], 2, '.', ''),
                    'reward_rule_id' => $summary['reward_rule_id'],
                    'reward_status_label' => $summary['reward_status_label'],
                    'reward_status_color' => $summary['reward_status_color'],
                ],
                'employee_img' => $employee->employee_img? 'public/EmployeeImages/'.$employee->employee_img[0] : 'no images',
                'has_attended_today' => $statuses['has_attended_today'],
                'is_working_now' => $statuses['is_working_now'],
                'is_came_on_time' => $statuses['is_came_on_time'],
                'wifi_status' => $this->employeeWifiStatus($employee),
                'is_suspended' => (bool) ($employee->is_suspended ?? false),
                'suspended_at' => $employee->suspended_at?->toIso8601String(),
                'suspension_reason' => $employee->suspension_reason,
            ];
        });
    }

     public function workingTimes()
    {
        try {
            $query = EmployeeDetail::with('user:id,name');
            if (Schema::hasColumn('employee_details', 'is_suspended')) {
                $query->where('is_suspended', false);
            }
            $employees = $query->orderBy('created_at', 'desc')
                ->get(['user_id', 'id', 'start_work_time', 'end_work_time', 'number_of_work_hours','employee_img']);

            $formatted = $employees->map(function ($employee) {
                $statuses = $this->getAttendanceStatuses($employee->id, $employee->start_work_time);
                return [
                    'id' => $employee->id,
                    'user_name' => $employee->user?->name,
                    'start_work_time' => \Carbon\Carbon::parse($employee->start_work_time)->format('g:i A'),
                    'end_work_time' => \Carbon\Carbon::parse($employee->end_work_time)->format('g:i A'),
                    'number_of_work_hours' => $employee->number_of_work_hours,
                    'employee_img' => $employee->employee_img? 'public/EmployeeImages/'.$employee->employee_img[0] : 'no images',
                    'has_attended_today' => $statuses['has_attended_today'],
                    'is_working_now' => $statuses['is_working_now'],
                    'is_came_on_time' => $statuses['is_came_on_time'],
                ];
            });

            return response()->json(['status' => 'success',
             'working_times' => $formatted,

             ]
             , 200);
        } catch (QueryException $e) {
            return response(['status' => 'error', 'message' => __('messages.retrieve_data_error')], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        }
    }

   public function financialDues()
    {
        try {
            $query = EmployeeDetail::with('user:id,name');
            if (Schema::hasColumn('employee_details', 'is_suspended')) {
                $query->where('is_suspended', false);
            }
            $employees = $query->orderBy('created_at', 'desc')
                ->get(['id', 'salary', 'debts', 'user_id','employee_img']);

            $formatted = $employees->map(function ($employee) {
                return [
                    'id' => $employee->id,
                    'user_name' => $employee->user?->name,
                    'salary' => $employee->salary,
                    'debts' => $employee->debts,
                    'employee_img' => $employee->employee_img? 'public/EmployeeImages/'.$employee->employee_img[0] : 'no images',

                ];
            });

            return response()->json(['status' => 'success',
             'financial_dues' => $formatted,

             ]
             , 200);
        } catch (QueryException $e) {
            return response(['status' => 'error', 'message' => __('messages.retrieve_data_error')], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        }
    }

    private function getAttendanceStatuses($employeeId, $startWorkTime) {
        $today = Carbon::now()->toDateString();
        $scans = EmployeeAttendanceScan::where('employee_id', $employeeId)
                    ->whereDate('work_date', $today)
                    ->orderBy('id', 'asc')   // ترتيب حسب ID لضمان الترتيب الصحيح
                    ->get();
        
        $has_attended_today = false;
        $is_working_now = false;
        $is_came_on_time = false;

        if ($scans->isNotEmpty()) {
            $has_attended_today = true;
            $firstScanIn = $scans->where('direction', 'in')->first();
            
            $lastScan = $scans->last();
            if ($lastScan && strtolower(trim($lastScan->direction)) === 'in') {
                $is_working_now = true;
            }

            if ($firstScanIn && $startWorkTime) {
                $startTimeStr = $today . ' ' . $startWorkTime;
                $startTime = Carbon::parse($startTimeStr);
                $firstScanTime = Carbon::parse($firstScanIn->scanned_at);
                
                if ($firstScanTime->lessThanOrEqualTo($startTime->addMinutes(15))) {
                    $is_came_on_time = true;
                }
            }
        } else {
            $legacy = EmployeeAttendance::where('employee_id', $employeeId)
                        ->whereDate('date', $today)
                        ->first();
            if ($legacy) {
                $has_attended_today = true;
                if ($legacy->arrived_at && ($legacy->left_at === null || $legacy->left_at === '00:00:00' || trim($legacy->left_at) === '')) {
                    $is_working_now = true;
                }
                if ($legacy->arrived_at && $startWorkTime) {
                    $startTimeStr = $today . ' ' . $startWorkTime;
                    $startTime = Carbon::parse($startTimeStr);
                    $firstScanTime = Carbon::parse($legacy->arrived_at);
                    if ($firstScanTime->lessThanOrEqualTo($startTime->addMinutes(15))) {
                        $is_came_on_time = true;
                    }
                }
            }
        }

        return [
            'has_attended_today' => $has_attended_today,
            'is_working_now' => $is_working_now,
            'is_came_on_time' => $is_came_on_time,
        ];
    }

private function getEmployeeFinancialData($employeeId)
{
    $employee = EmployeeDetail::with('user:id,name')->findOrFail($employeeId);

    return [
        'employee_id' => $employee->id,
        'employee_name' => $employee->user->name,
        'salary' => $employee->salary,
        'debts' => $employee->debts,
        'points' => app(EmployeePointsService::class)->getTotalNetPoints((int) $employee->id),
        'hour_work_price' => $employee->hour_work_price,
        'total_work_hours' => $employee->total_work_hours,
        'number_of_work_hours' => $employee->number_of_work_hours,
        'total' => round(((float) $employee->salary) - ((float) $employee->debts)),
    ];
}

private function getEmployeeAdvancesData(EmployeeDetail $employee, Carbon $month): array
{
    $start = $month->copy()->startOfMonth();
    $end = $month->copy()->endOfMonth();

    $orders = EmployeeOrder::query()
        ->where('employee_id', $employee->id)
        ->where('type', 'loan')
        ->whereBetween('created_at', [$start, $end])
        ->orderBy('created_at', 'desc')
        ->get();

    $advances = $orders->map(function (EmployeeOrder $order) {
        $created = Carbon::parse($order->created_at);

        return [
            'id' => $order->id,
            'status' => $order->status,
            'amount' => (float) ($order->loan_value ?? 0),
            'day' => $created->format('l'),
            'date' => $created->toDateString(),
            'time' => $created->format('h:i A'),
        ];
    })->values();

    $approvedTotal = $orders
        ->filter(fn ($order) => in_array($order->status, ['approved', 'paid'], true))
        ->sum(fn ($order) => (float) ($order->loan_value ?? 0));

    return [
        'employee' => [
            'id' => $employee->id,
            'name' => $employee->user?->name,
        ],
        'month' => $month->format('Y-m'),
        'advances' => $advances,
        'total' => (float) $orders->sum(fn ($order) => (float) ($order->loan_value ?? 0)),
        'approved_total' => (float) $approvedTotal,
    ];
}

private function getEmployeeMonthlyFinancialData($employeeId, ?string $monthValue = null, ?string $dateValue = null): array
{
    $employee = EmployeeDetail::with('user:id,name')->findOrFail($employeeId);

    /** @var AttendanceSalaryService $salaryService */
    $salaryService = app(AttendanceSalaryService::class);

    $selectedDate = null;
    if ($dateValue) {
        $selectedDate = Carbon::createFromFormat('Y-m-d', $dateValue)->startOfDay();
    }

    $month = $selectedDate
        ? $selectedDate->copy()->startOfMonth()
        : ($monthValue
            ? Carbon::createFromFormat('Y-m', $monthValue)->startOfMonth()
            : Carbon::now()->startOfMonth());

    $isDayView = $selectedDate !== null;

    if ($isDayView) {
        $start = $selectedDate->copy()->startOfDay();
        $end = $selectedDate->copy()->endOfDay();
    } else {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
    }

    $workedMinutes = $salaryService->sumWorkedMinutesBetween($employee->id, $start, $end);
    $salaryRow = $salaryService->buildAttendanceReportRow(
        $employee,
        $start,
        $end,
        $workedMinutes,
        (int) $month->month,
        (int) $month->year
    );

    $scanDates = EmployeeAttendanceScan::query()
        ->where('employee_id', $employee->id)
        ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
        ->distinct()
        ->pluck('work_date')
        ->map(fn ($date) => $date instanceof Carbon ? $date->toDateString() : Carbon::parse($date)->toDateString());

    $legacyDates = EmployeeAttendance::query()
        ->where('employee_id', $employee->id)
        ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
        ->where('worked_minutes', '>', 0)
        ->pluck('date')
        ->map(fn ($date) => $date instanceof Carbon ? $date->toDateString() : Carbon::parse($date)->toDateString());

    $attendanceDates = $scanDates->merge($legacyDates)->unique()->values();
    $lateDays = 0;
    $delayMinutes = 0;

    foreach ($attendanceDates as $dateStr) {
        $firstScan = EmployeeAttendanceScan::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $dateStr)
            ->where('direction', 'in')
            ->orderBy('scanned_at')
            ->first();

        $firstCheckIn = $firstScan?->scanned_at;
        if (! $firstCheckIn) {
            $legacy = EmployeeAttendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', $dateStr)
                ->first();
            if ($legacy?->arrived_at) {
                $firstCheckIn = Carbon::parse($dateStr.' '.$legacy->arrived_at);
            }
        }

        if ($employee->start_work_time && $firstCheckIn) {
            $allowedStart = Carbon::parse($dateStr.' '.$employee->start_work_time)->addMinutes(15);
            if (Carbon::parse($firstCheckIn)->gt($allowedStart)) {
                $lateDays++;
                $delayMinutes += (int) ($allowedStart->diffInMinutes(Carbon::parse($firstCheckIn), true));
            }
        }
    }

    $rewardAmount = (float) ($salaryRow['reward_amount'] ?? 0);

    if ($isDayView) {
        $advancesTotal = 0.0;
    } else {
        $advancesData = $this->getEmployeeAdvancesData($employee, $month);
        $advancesTotal = (float) $advancesData['approved_total'];
    }

    $grossEntitlement = (float) ($salaryRow['total_salary'] ?? 0) + $rewardAmount;
    $finalNet = $grossEntitlement - $advancesTotal;

    $selectedMonthLabel = $isDayView
        ? $selectedDate->format('l, F j, Y')
        : $month->format('F Y');

    return array_merge($this->getEmployeeFinancialData($employeeId), [
        'view' => $isDayView ? 'day' : 'month',
        'month' => $month->format('Y-m'),
        'selected_date' => $isDayView ? $selectedDate->toDateString() : null,
        'selected_month' => $selectedMonthLabel,
        'base_salary' => $employee->salary !== null ? number_format((float) $employee->salary, 2, '.', '') : null,
        'attendance_days' => $attendanceDates->count(),
        'absent_days' => max(0, (int) $salaryRow['required_working_days'] - $attendanceDates->count()),
        'late_days' => $lateDays,
        'delay_minutes' => $delayMinutes,
        'delay_hours' => $salaryService->formatHours((int) $delayMinutes),
        'overtime_hours' => $salaryRow['overtime_hours'] ?? '0.00',
        'overtime_salary' => $salaryRow['overtime_salary'] ?? '0.00',
        'normal_salary' => $salaryRow['normal_salary'] ?? '0.00',
        'period_salary' => $salaryRow['total_salary'] ?? '0.00',
        'deductions' => number_format($advancesTotal, 2, '.', ''),
        'bonuses' => number_format($rewardAmount, 2, '.', ''),
        'additions' => number_format($rewardAmount, 2, '.', ''),
        'advances' => number_format($advancesTotal, 2, '.', ''),
        'gross_entitlement' => number_format($grossEntitlement, 2, '.', ''),
        'final_net_entitlement' => number_format($finalNet, 2, '.', ''),
        'total' => number_format($finalNet, 2, '.', ''),
        'attendance_summary' => $salaryRow,
    ]);
}


    public function showFinancialDetails(Request $request)
{
    try {
        $request->validate([
            'employee_id' => 'required|exists:employee_details,id',
            'month' => ['nullable', 'date_format:Y-m'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $data = $this->getEmployeeMonthlyFinancialData(
            $request->employee_id,
            $request->month,
            $request->date
        );
        $employee = EmployeeDetail::findOrFail($request->employee_id);
        return response()->json([
            'status'=>'success',
            'financial_details' => $data,
            'employee_img' => $employee->employee_img? 'public/EmployeeImages/'.$employee->employee_img[0] : 'no images',

        ],200);

    } catch (ValidationException $e) {
        return response([
            'status' => 'error',
            'message' => __('messages.validation_failed'),
        ], 200);
    } catch (ModelNotFoundException $e) {
        return response([
            'status' => 'error',
            'message' => __('messages.employee_not_found')
        ], 200);
    } catch (\Exception $e) {
        return response([
            'status' => 'error',
            'message' => __('messages.something_wrong')
        ], 200);
    }
}

    public function paySalary(Request $request, PayrollService $payroll)
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employee_details,id'],
            'salary_to_pay' => ['required', 'numeric', 'gt:0'],
            'month' => ['required', 'date_format:Y-m'],
            'box_id' => ['required', 'integer', 'exists:boxes,id'],
            'payment_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $batch = $payroll->pay(
            $request->user(),
            $data['month'],
            (int) $data['box_id'],
            $data['payment_date'] ?? now()->toDateString(),
            [[
                'employee_id' => (int) $data['employee_id'],
                'amount_paid' => (float) $data['salary_to_pay'],
            ]],
            $data['notes'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => __('messages.salary_paid'),
            'batch' => $batch,
        ]);
    }
    public function addEmployee(Request $request)
    {
        $uploadedPaths = [];
        $saved = false;

        try {
            $this->applyEmptyWeeklyDaysOffMarker($request);
            $request->merge([
                'phone' => $this->normalizeEmployeePhone($request->input('phone')),
                'sub_phone' => $this->normalizeEmployeePhone($request->input('sub_phone')),
            ]);
            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255', $this->uniqueActiveUserEmailRule()],
                'password' => ['required', 'string', 'min:8', 'confirmed'],
                'phone' => [
                    'required',
                    'regex:/^\+\d{3}\ \d{9}$/',
                    $this->uniqueActiveUserPhoneRule(),
                ],
                'sub_phone' => [
                    'nullable',
                    'regex:/^\+\d{3}\ \d{9}$/',
                    'different:phone', // Must not be the same as phone
                ],
                'hour_work_price' => ['required','numeric','min:0'],
                'overtime_work_price' => ['required','numeric','min:0'],
                'number_of_work_hours'=> ['required','integer','min:1'],
                'start_work_time' => ['required', 'date_format:H:i'],
                'employee_img' => ['nullable','array'],
                'employee_img.*' => ['image'],

                'document_img' => ['nullable','array'],
                'document_img.*' => ['image'],
                'permissions' => ['nullable', 'array'],
                'permissions.*' => ['integer', 'exists:permissions,id'],
                'visible_box_ids' => ['nullable', 'array'],
                'visible_box_ids.*' => ['integer', 'exists:boxes,id'],

                'weekly_days_off' => ['nullable', 'array'],
                'weekly_days_off.*' => ['in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
                'weekly_days_off_empty' => ['nullable', 'boolean'],

                // Fingerprint (optional)
                'fingerprint_enabled' => ['nullable', 'boolean'],
                'can_delegate_permissions' => ['nullable', 'boolean'],
                'device_user_id' => [
                    'nullable',
                    'string',
                    'max:120',
                    $this->uniqueActiveEmployeeDeviceUserIdRule(),
                ],

            ]);

            [$user, $employee] = DB::transaction(function () use ($request, $data, &$uploadedPaths) {
                $this->scrubSoftDeletedUserConflicts($data['email'], $data['phone'] ?? null);
                $this->scrubSoftDeletedDeviceUserIdConflict($data['device_user_id'] ?? null);

                $user = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => Hash::make($data['password']),
                    'type' => 'employee',
                    'phone' => $data['phone'],
                    'sub_phone' => $data['sub_phone'] ?? null,
                ]);

                $employeeImage = $this->uploadImages($request, 'employee_img', 'EmployeeImages', $uploadedPaths);
                $documentImage = $this->uploadImages($request, 'document_img', 'EmployeeDocumetImages', $uploadedPaths);

                $start = Carbon::createFromFormat('H:i', $data['start_work_time']);
                $end = $start->copy()->addHours((int) $data['number_of_work_hours']);
                $endTime = $end->format('H:i');

                $employee = EmployeeDetail::create([
                    'user_id' => $user->id,
                    'hour_work_price' => $data['hour_work_price'],
                    'overtime_work_price' => $data['overtime_work_price'],
                    'number_of_work_hours' => $data['number_of_work_hours'],
                    'start_work_time' => $data['start_work_time'],
                    'end_work_time' => $endTime,
                    'weekly_days_off' => $this->normalizeWeeklyDaysOff($data['weekly_days_off'] ?? null),
                    'employee_img' => $employeeImage,
                    'document_img' => $documentImage,
                    'fingerprint_enabled' => $this->actorCanManageEmployeeFingerprint($request)
                        ? (bool) ($data['fingerprint_enabled'] ?? false)
                        : false,
                    'can_delegate_permissions' => ($request->user()?->type ?? null) === 'admin'
                        ? (bool) ($data['can_delegate_permissions'] ?? false)
                        : false,
                    'device_user_id' => $this->actorCanManageEmployeeFingerprint($request)
                        ? $this->normalizeDeviceUserId($data['device_user_id'] ?? null)
                        : null,
                ]);

                $newPermissionIds = $this->actorCanManageEmployeePermissions($request)
                    ? $this->normalizePermissionIds($data['permissions'] ?? [])
                    : [];
                if (($request->user()?->type ?? null) === 'employee') {
                    $newPermissionIds = array_values(array_intersect(
                        $newPermissionIds,
                        $this->delegablePermissionIdsForActor($request)
                    ));
                }

                if (!empty($newPermissionIds)) {
                    foreach ($newPermissionIds as $permissionId) {
                        EmployeePermission::create([
                            'employee_id' => $employee->id,
                            'permission_id' => $permissionId,
                        ]);
                    }
                }

                if (($request->user()?->type ?? null) === 'admin') {
                    $this->syncEmployeeVisibleBoxes(
                        $employee,
                        $this->normalizeBoxIds($data['visible_box_ids'] ?? [])
                    );
                }

                Logs::createLog('اضافة موظف جديد', 'اضافة الموظف '.$data['name'], 'employees');
                if (config('platform.mode') === 'platform') {
                    app(\App\Tenancy\Runtime\AccountMail::class)->welcomeEmployee($user);
                }

                return [$user, $employee];
            });
            $saved = true;
        } catch (ValidationException $e) {
            return response(['status' => 'error', 'message' => __('messages.validation_failed'), 'errors' => $e->errors()], 200);
        } catch (QueryException $e) {
            return response(['status' => 'error', 'message' => __('messages.create_data_error')], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.failed_to_create_employee')], 200);
        } finally {
            if (! $saved && $uploadedPaths !== []) {
                File::delete($uploadedPaths);
            }
        }

        $message = __('messages.employee_created_successfully');
        if (config('platform.mode') !== 'platform') {
            try {
                Mail::to($user->email)->send(new NewEmployeeAccountMail($user->email, $data['password']));
            } catch (\Exception $e) {
                Log::warning('employee.welcome_email_failed', [
                    'employee_id' => $employee->id,
                    'exception' => get_class($e),
                ]);
                $message = __('messages.employee_created_email_failed');
            }
        }

        return response([
            'status' => 'success',
            'message' => $message,
            'employee_id' => $employee->id,
        ], 200);
    }

    private function uploadImages(Request $request, string $field, string $directory, array &$uploadedPaths): array
    {
        $names = [];
        foreach ($request->file($field, []) ?? [] as $file) {
            $name = app(MediaUploadService::class)->storePublic($file, $directory, MediaUploadService::imageMimes());
            if (config('platform.mode') !== 'platform') {
                $uploadedPaths[] = public_path($directory.'/'.$name);
            }
            $names[] = $name;
        }

        return $names;
    }

    public function editEmployee(Request $request)
    {
        try{
            $this->applyEmptyWeeklyDaysOffMarker($request);
            $request->merge([
                'phone' => $this->normalizeEmployeePhone($request->input('phone')),
                'sub_phone' => $this->normalizeEmployeePhone($request->input('sub_phone')),
            ]);
            $request->validate(['employee_id' => ['required', 'exists:employee_details,id'],
        ]);
        $employee = EmployeeDetail::findOrFail($request->employee_id);
        $userId = $employee->user_id;
        $data = $request->validate([
            'email' => [
                    'required',
                    'string',
                    'email',
                    'max:255',
                    $this->uniqueActiveUserEmailRule($userId),
                    ],
            'name' => ['required', 'string', 'max:255'],
            'phone' => [
                        'required',
                        'regex:/^\+\d{3}\ \d{9}$/',
                         $this->uniqueActiveUserPhoneRule($userId),
                    ],
            'sub_phone' => [
                        'nullable',
                        'regex:/^\+\d{3}\ \d{9}$/', ],    
            'hour_work_price' => ['required', 'numeric', 'min:0'],
            'overtime_work_price' => ['required', 'numeric', 'min:0'],
            'number_of_work_hours' => ['required', 'integer', 'min:0'],
            'start_work_time' => ['required', 'string', 'max:255'],

            'employee_img' => ['nullable','array'],
            'employee_img.*' => ['nullable'],

            'document_img.*' => ['nullable','array'],
            'document_img.*' => ['nullable'],


            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['integer', 'exists:permissions,id'],
            'visible_box_ids' => ['nullable', 'array'],
            'visible_box_ids.*' => ['integer', 'exists:boxes,id'],

            'weekly_days_off' => ['nullable', 'array'],
            'weekly_days_off.*' => ['in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
            'weekly_days_off_empty' => ['nullable', 'boolean'],

            // Fingerprint (optional)
            'fingerprint_enabled' => ['nullable', 'boolean'],
            'can_delegate_permissions' => ['nullable', 'boolean'],
            'device_user_id' => [
                'nullable',
                'string',
                'max:120',
                $this->uniqueActiveEmployeeDeviceUserIdRule((int) $request->input('employee_id')),
            ],
        ]);
    
        $employee = EmployeeDetail::findOrFail($request['employee_id']);
        $user = $employee->user;
    
        // Exclude 'name' and 'employee_id' from the update data
        $updateData = Arr::except($data, ['name','phone','sub_phone','weekly_days_off_empty']);

        $start = Carbon::createFromFormat('H:i', $updateData['start_work_time']);
        $end = $start->copy()->addHours((int) $updateData['number_of_work_hours']);
        $updateData['end_work_time'] = $end->format('H:i'); 
        if (array_key_exists('weekly_days_off', $updateData)) {
            $updateData['weekly_days_off'] = $this->normalizeWeeklyDaysOff($updateData['weekly_days_off']);
        }

        $finalEmployeeImages = CommonUse::handleImageUpdate(
            $request,
            'employee_img',
            'EmployeeImages',
            $employee->employee_img ?? []
        );

        $finalDocumentImages = CommonUse::handleImageUpdate(
            $request,
            'document_img',
            'EmployeeDocumetImages',
            $employee->document_img ?? []
        );
        
        if (array_key_exists('device_user_id', $updateData)) {
            $updateData['device_user_id'] = $this->normalizeDeviceUserId($updateData['device_user_id']);
        }

        if (! $this->actorCanManageEmployeeFingerprint($request)) {
            unset($updateData['fingerprint_enabled'], $updateData['device_user_id']);
        }
        if (($request->user()?->type ?? null) !== 'admin') {
            unset($updateData['can_delegate_permissions']);
        }

        $finalData = array_merge($updateData,
        ['employee_img'=> $finalEmployeeImages],
        ['document_img'=> $finalDocumentImages]);
        // Update employee record
        $employee->update($finalData);

        $this->scrubSoftDeletedUserConflicts($request->email, $request->phone);
        $this->scrubSoftDeletedDeviceUserIdConflict($request->input('device_user_id'));

        $user->update([
             'email'=> $request->email,

            'name'=>$request->name,
            'phone'=>$request->phone,
            'sub_phone'=>$request->sub_phone,

        ]);

        $existingPermissionIds = EmployeePermission::where('employee_id', $employee->id)
            ->pluck('permission_id')
            ->map(fn ($id) => (int) $id)
            ->toArray();

        $newPermissionIds = $this->normalizePermissionIds($request->input('permissions', [])); // array or empty array if nothing selected
        $newPermissionIds = $this->allowedPermissionIdsForActor(
            $request,
            $employee,
            $newPermissionIds,
            $existingPermissionIds
        );

        $toAdd = array_diff($newPermissionIds, $existingPermissionIds);
        $toDelete = array_diff($existingPermissionIds, $newPermissionIds);

        // Delete unchecked permissions
        if (!empty($toDelete)) {
            EmployeePermission::where('employee_id', $employee->id)
                ->whereIn('permission_id', $toDelete)
                ->delete();
        }

        // Add newly checked permissions
         if (!empty($toAdd)) {
        foreach ($toAdd as $permissionId) {
            EmployeePermission::create([
                'employee_id' => $employee->id,
                'permission_id' => $permissionId,
            ]);
        }
    }

            if (($request->user()?->type ?? null) === 'admin') {
                $this->syncEmployeeVisibleBoxes(
                    $employee,
                    $this->normalizeBoxIds($data['visible_box_ids'] ?? [])
                );
            }

            Logs::createLog('تعديل بيانات موظف ','تعديل بيانات الموظف'.' '. $request->name,'employees');

            return response(['status' => 'success', 'message' => __('messages.employee_updated_successfully')], 200);
        
        } catch (ValidationException $e) {
            return response(['status' => 'error', 'message' => __('messages.validation_failed'), 'errors' => $e->errors()], 200);
        } catch (ModelNotFoundException $e) {
            return response(['status' => 'error', 'message' => __('messages.employee_not_found')], 200);
        } catch (QueryException $e) {
            return response(['status' => 'error',
             'message' => __('messages.update_data_error')], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.failed_to_update_employee')], 200);
        }
    }

    public function changeEmployeePassword(Request $request)
    {
        try {
            $data = $request->validate([
                'employee_id' => ['required', 'integer', 'exists:employee_details,id'],
                'password' => ['required', 'string', 'min:8', 'confirmed'],
            ]);

            $employee = EmployeeDetail::with('user')->findOrFail($data['employee_id']);

            if (! $employee->user) {
                return response()->json([
                    'status' => 'error',
                    'message' => __('messages.employee_not_found'),
                ], 200);
            }

            $employee->user->forceFill([
                'password' => Hash::make($data['password']),
            ])->save();

            Logs::createLog(
                'تغيير كلمة سر موظف',
                'تم تغيير كلمة سر الموظف '.$employee->user->name,
                'employees',
            );

            return response()->json([
                'status' => 'success',
                'message' => __('messages.employee_password_updated_successfully'),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.employee_not_found'),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.failed_to_update_employee'),
            ], 200);
        }
    }


    /**
     * Soft delete an employee (and their linked user account). All
     * related records — attendance, points logs, tasks, orders, etc. —
     * stay intact in the database so historical reports keep working.
     * The employee simply disappears from active listings.
     */
    public function deleteEmployee(Request $request)
    {
        try {
            $request->validate([
                'employee_id' => ['required', 'integer', 'exists:employee_details,id'],
            ]);

            $employee = EmployeeDetail::with('user')->findOrFail($request->employee_id);
            $employeeName = $employee->user?->name ?? '—';

            DB::transaction(function () use ($employee) {
                $this->releaseEmployeeUniqueFieldsForSoftDelete($employee);

                if ($employee->user) {
                    $this->releaseUserUniqueFieldsForSoftDelete($employee->user);
                    $employee->user->delete();
                }
                $employee->delete();
            });

            Logs::createLog(
                'حذف موظف',
                'تم حذف الموظف '.$employeeName,
                'employees',
            );

            return response()->json([
                'status' => 'success',
                'message' => __('messages.employee_deleted_successfully'),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.employee_not_found'),
            ], 200);
        } catch (QueryException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.failed_to_delete_employee'),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.failed_to_delete_employee'),
            ], 200);
        }
    }

    public function suspendEmployee(Request $request)
    {
        try {
            $data = $request->validate([
                'employee_id' => ['required', 'integer', 'exists:employee_details,id'],
                'reason' => ['nullable', 'string', 'max:500'],
            ]);

            if (! Schema::hasColumn('employee_details', 'is_suspended')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'ميزة تجميد الموظفين غير مفعلة بعد. شغل migrations أولاً.',
                ], 200);
            }

            $employee = EmployeeDetail::with('user')->findOrFail((int) $data['employee_id']);
            $employeeName = $employee->user?->name ?? '—';

            DB::transaction(function () use ($employee, $request, $data) {
                $updates = [
                    'is_suspended' => true,
                    'suspended_at' => now(),
                    'suspended_by' => $request->user()?->id,
                    'suspension_reason' => trim((string) ($data['reason'] ?? '')) ?: null,
                ];
                if (Schema::hasColumn('employee_details', 'wifi_connected')) {
                    $updates['wifi_connected'] = false;
                }
                if (Schema::hasColumn('employee_details', 'network_connected')) {
                    $updates['network_connected'] = false;
                }

                $employee->forceFill($updates)->save();

                if ($employee->user) {
                    $employee->user->tokens()->delete();
                    if (Schema::hasColumn('users', 'fcm_token')) {
                        $employee->user->forceFill(['fcm_token' => null])->save();
                    }
                }
            });

            Logs::createLog(
                'تجميد موظف',
                'تم تجميد الموظف '.$employeeName,
                'employees',
            );

            return response()->json([
                'status' => 'success',
                'message' => 'تم تجميد الموظف بنجاح',
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.employee_not_found'),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'فشل تجميد الموظف',
            ], 200);
        }
    }

    public function restoreSuspendedEmployee(Request $request)
    {
        try {
            $data = $request->validate([
                'employee_id' => ['required', 'integer', 'exists:employee_details,id'],
            ]);

            if (! Schema::hasColumn('employee_details', 'is_suspended')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'ميزة تجميد الموظفين غير مفعلة بعد. شغل migrations أولاً.',
                ], 200);
            }

            $employee = EmployeeDetail::with('user')->findOrFail((int) $data['employee_id']);
            $employeeName = $employee->user?->name ?? '—';

            $employee->forceFill([
                'is_suspended' => false,
                'suspended_at' => null,
                'suspended_by' => null,
                'suspension_reason' => null,
            ])->save();

            Logs::createLog(
                'إلغاء تجميد موظف',
                'تم إلغاء تجميد الموظف '.$employeeName,
                'employees',
            );

            return response()->json([
                'status' => 'success',
                'message' => 'تم إلغاء تجميد الموظف بنجاح',
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.employee_not_found'),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'فشل إلغاء تجميد الموظف',
            ], 200);
        }
    }


    // retrieve the permissions in the system
    public function allPermissions(){
        try{
            $query = Permission::query()
                ->where('name_en', '!=', 'Expenses and Financial Affairs')
                ->orderBy('id');
            if (($requestUser = request()->user()) && $requestUser->type === 'employee') {
                if ($this->actorCanManageEmployeePermissions(request())) {
                    $query->whereIn('id', $this->delegablePermissionIdsForActor(request()));
                } elseif ($this->actorCanViewEmployeePermissions(request()) && $this->permissionsGrantPolicyColumnExists()) {
                    $query->where(function ($q) {
                        $q->whereNull('grant_policy')
                            ->orWhere('grant_policy', '!=', self::GRANT_POLICY_ADMIN_ONLY);
                    });
                } elseif ($this->actorCanViewEmployeePermissions(request())) {
                    $query->whereNotIn('name_en', $this->adminOnlyGrantablePermissionNames());
                } else {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'غير مسموح لك بمشاهدة الصلاحيات.',
                    ], 403);
                }
            }

            $columns = $this->permissionsGrantPolicyColumnExists()
                ? ['id','name','name_en','grant_policy']
                : ['id','name','name_en'];

            $permissions = $query
                ->get($columns)
                ->map(fn (Permission $permission) => $this->formatSystemPermission($permission))
                ->values();
            return response()->json([
                'status' => 'success',
                'permissions' => $permissions,
                'permissions of the system' => $permissions,
                'boxes' => ($requestUser?->type ?? null) === 'admin'
                    ? $this->visibleBoxesPayload()
                    : [],
            ], 200);
        } catch (QueryException $e) {
            return response(['status' => 'error', 'message' => __('messages.retrieve_data_error')], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        }        
    
    }

    // retrieve employee details and permissions
    public function getEmployeePermissions(Request $request){

        try{
            $request->validate([
                'employee_id'=>'required|exists:employee_details,id',
            ]);

            $employee = EmployeeDetail::with('user')->findOrFail($request->employee_id);

            $canViewPermissions = $this->actorCanViewEmployeePermissions($request);
            $employeeVisibleBoxes = $canViewPermissions
                ? $this->employeeVisibleBoxesPayload($employee)
                : [];

            Log::debug('employee.permissions.details', [
                'actor_user_id' => $request->user()?->id,
                'actor_user_type' => $request->user()?->type,
                'employee_id' => $employee->id,
                'can_view_permissions' => $canViewPermissions,
                'visible_box_ids' => collect($employeeVisibleBoxes)
                    ->pluck('box_id')
                    ->map(fn ($id) => (int) $id)
                    ->all(),
            ]);

            $employeePermissions = $canViewPermissions
                ? $employee->permissions->map(function($permission){

                return [
                    "permission_id" => $permission->permission->id,
                    "permission_name" => $permission->permission->name,
                    "permission_name_en" => $permission->permission->name_en,

                ];
            })
                : collect();

            return response()->json(['status'=>'success',
            'employee_details' => (new EmployeeDetailResource($employee))->resolve($request),


            'permissions'=>$employeePermissions,
            'visible_boxes' => $employeeVisibleBoxes,
        
        ],200);
        
        
        }

         catch (ValidationException $e) {
            return response(['status' => 'error', 'message' => __('messages.validation_failed'), 'errors' => $e->errors()], 200);
        } catch (ModelNotFoundException $e) {
            return response(['status' => 'error', 'message' => __('messages.employee_not_found')], 200);
        } catch (QueryException $e) {
            return response(['status' => 'error',
             'message' => __('messages.retrieve_data_error')], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        }


    }
    public function updatePermissionGrantPolicy(Request $request)
    {
        try {
            if (! $this->permissionsGrantPolicyColumnExists()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Permission grant policy is not migrated yet.',
                ], 200);
            }

            $data = $request->validate([
                'permission_id' => ['required', 'integer', 'exists:permissions,id'],
                'grant_policy' => [
                    'required',
                    Rule::in([
                        self::GRANT_POLICY_ADMIN_ONLY,
                        self::GRANT_POLICY_PERMISSIONS_MANAGE,
                    ]),
                ],
                'apply_to_group' => ['nullable', 'boolean'],
            ]);

            $permission = Permission::query()->findOrFail($data['permission_id']);
            $applyToGroup = (bool) ($data['apply_to_group'] ?? false);
            $permissionIds = [(int) $permission->id];

            if ($applyToGroup) {
                $groupKey = $this->permissionGroupKey($permission->name_en);
                $permissionIds = Permission::query()
                    ->get(['id', 'name_en'])
                    ->filter(fn (Permission $candidate) => $this->permissionGroupKey($candidate->name_en) === $groupKey)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all();
            }

            Permission::query()
                ->whereIn('id', $permissionIds)
                ->update([
                    'grant_policy' => $data['grant_policy'],
                    'updated_at' => now(),
                ]);

            $permissions = Permission::query()
                ->whereIn('id', $permissionIds)
                ->orderBy('id')
                ->get(['id', 'name', 'name_en', 'grant_policy'])
                ->map(fn (Permission $item) => $this->formatSystemPermission($item))
                ->values();

            return response()->json([
                'status' => 'success',
                'message' => 'Permission policy updated successfully.',
                'permissions' => $permissions,
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }



    // get report of employee data and attendance times
    public function employeeReportData(Request $request){
        try{
            $request->validate([
                'employee_id'=>'required|integer|exists:employee_details,id',
                'from_date' => 'required|date',
                'to_date' => 'required|date',

            ]);
            $employee = EmployeeDetail::with('user:id,name')->findOrFail($request->employee_id);
            $month = Carbon::parse($request->from_date)->startOfMonth();
            $attendances = $employee->attendances()
                ->whereBetween('date', [
                    Carbon::parse($request->from_date)->toDateString(),
                    Carbon::parse($request->to_date)->toDateString(),
                ])
                ->get();
            $financialData = $this->getEmployeeMonthlyFinancialData($employee->id, $month->format('Y-m'));
            $advancesData = $this->getEmployeeAdvancesData($employee, $month);
       // 🔹 First render HTML from the Blade
        $reportHtml = view('pdf.employee-report', [
            'attendances' => $attendances,
            'financialData' => $financialData,
            'advancesData' => $advancesData,
            'month' => $month->format('F Y'),

        ])->render();

        // 🔹 Fix Arabic text
        $arabic = new Arabic();
        $positions = $arabic->arIdentify($reportHtml);

        for ($i = count($positions) - 1; $i >= 0; $i -= 2) {
            $utf8ar = $arabic->utf8Glyphs(
                substr($reportHtml, $positions[$i - 1], $positions[$i] - $positions[$i - 1])
            );
            $reportHtml = substr_replace($reportHtml, $utf8ar, $positions[$i - 1], $positions[$i] - $positions[$i - 1]);
        }

        // 🔹 Load fixed HTML into PDF
        $pdf = Pdf::loadHTML($reportHtml);

        return $pdf->download('employee-report.pdf');
        }

     catch (ValidationException $e) {
            return response(['status' => 'error', 'message' => __('messages.validation_failed'), 'errors' => $e->errors()], 200);
        } catch (ModelNotFoundException $e) {
            return response(['status' => 'error', 'message' => __('messages.employee_not_found')], 200);
        } catch (QueryException $e) {
            return response(['status' => 'error',
             'message' => __('messages.something_wrong')], 200);
        } catch (\Exception $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        }
    }

    /**
     * سجل دوام الموظف (مسحات دخول/خروج) للعرض على الأدمن.
     */
    public function employeeAttendanceHistory(Request $request)
    {
        try {
            $request->validate([
                'employee_id' => 'required|integer|exists:employee_details,id',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date|after_or_equal:from_date',
                'include_empty_days' => 'nullable|boolean',
            ]);

            $employee = EmployeeDetail::with('user:id,name')->findOrFail($request->employee_id);

            $from = $request->filled('from_date')
                ? Carbon::parse($request->from_date)->startOfDay()
                : now()->subDays(30)->startOfDay();
            $to = $request->filled('to_date')
                ? Carbon::parse($request->to_date)->endOfDay()
                : now()->endOfDay();

            $payload = $this->buildAttendanceHistoryPayload(
                $employee,
                $from,
                $to,
                true,
                $request->boolean('include_empty_days', true)
            );

            return response()->json(array_merge(['status' => 'success'], $payload), 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (ModelNotFoundException $e) {
            return response(['status' => 'error', 'message' => __('messages.employee_not_found')], 200);
        } catch (QueryException $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function weeklyOffAttendanceImportCandidates(Request $request, FingerprintAttendanceProcessor $processor)
    {
        try {
            $request->validate([
                'employee_id' => 'required|integer|exists:employee_details,id',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date|after_or_equal:from_date',
            ]);

            $employee = EmployeeDetail::findOrFail($request->employee_id);
            $from = $request->filled('from_date')
                ? Carbon::parse($request->from_date)->startOfDay()
                : now()->subDays(30)->startOfDay();
            $to = $request->filled('to_date')
                ? Carbon::parse($request->to_date)->endOfDay()
                : now()->endOfDay();

            $logs = FingerprintRawLog::query()
                ->where('processing_status', 'ignored')
                ->where('processing_error', 'weekly_off')
                ->whereBetween('scan_time', [$from, $to])
                ->orderBy('scan_time')
                ->get()
                ->filter(fn (FingerprintRawLog $log) => (int) ($processor->employeeForRawLog($log)?->id ?? 0) === (int) $employee->id)
                ->values();

            $days = [];
            foreach ($logs->groupBy(fn (FingerprintRawLog $log) => Carbon::parse($log->scan_time)->toDateString()) as $date => $dayLogs) {
                $hasRegisteredScans = EmployeeAttendanceScan::query()
                    ->where('employee_id', $employee->id)
                    ->whereDate('work_date', $date)
                    ->exists();

                if ($hasRegisteredScans) {
                    continue;
                }

                $first = $dayLogs->first();
                $last = $dayLogs->last();
                $days[] = [
                    'date' => $date,
                    'logs_count' => $dayLogs->count(),
                    'first_scan_at' => $first ? Carbon::parse($first->scan_time)->toIso8601String() : null,
                    'last_scan_at' => $last ? Carbon::parse($last->scan_time)->toIso8601String() : null,
                    'device_user_id' => (string) ($first?->device_user_id ?? ''),
                ];
            }

            return response()->json([
                'status' => 'success',
                'days' => [],
                'message' => 'weekly_off_import_deprecated',
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function importWeeklyOffAttendanceDay(Request $request, FingerprintAttendanceProcessor $processor)
    {
        try {
            $request->validate([
                'employee_id' => 'required|integer|exists:employee_details,id',
                'date' => 'required|date',
            ]);

            EmployeeDetail::findOrFail($request->employee_id);
            $date = Carbon::parse($request->date)->toDateString();

            return response()->json([
                'status' => 'success',
                'message' => 'weekly_off_import_deprecated',
                'imported_count' => 0,
                'date' => $date,
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    /**
     * سجل دوام المستخدم الحالي (موظف التطبيق).
     */
    public function employeeMyAttendanceHistory(Request $request)
    {
        if (config('platform.mode') === 'platform') {
            app(\App\Services\Platform\EmployeeAttendanceWorkspace::class)->assertSelf($request);
            $request->validate([
                'from_date' => ['nullable', 'date_format:Y-m-d'],
                'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            ]);
            $from = $request->filled('from_date') ? Carbon::parse($request->from_date) : now()->subDays(30);
            $to = $request->filled('to_date') ? Carbon::parse($request->to_date) : now();
            if ($to->lt($from) || $from->diffInDays($to, true) > 366) {
                throw \Illuminate\Validation\ValidationException::withMessages(['from_date' => 'فترة سجل الدوام لا تتجاوز سنة.']);
            }
        }
        try {
            $request->validate([
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date|after_or_equal:from_date',
            ]);

            $empRow = $request->user()->employee;
            if (! $empRow) {
                return response()->json([
                    'status' => 'error',
                    'message' => __('messages.employee_not_found'),
                ], 200);
            }

            $employee = EmployeeDetail::with('user:id,name')->findOrFail($empRow->id);

            $from = $request->filled('from_date')
                ? Carbon::parse($request->from_date)->startOfDay()
                : now()->subDays(30)->startOfDay();
            $to = $request->filled('to_date')
                ? Carbon::parse($request->to_date)->endOfDay()
                : now()->endOfDay();

            $payload = $this->buildAttendanceHistoryPayload($employee, $from, $to);

            return response()->json(array_merge(['status' => 'success'], $payload), 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (ModelNotFoundException $e) {
            return response(['status' => 'error', 'message' => __('messages.employee_not_found')], 200);
        } catch (QueryException $e) {
            return response(['status' => 'error', 'message' => __('messages.something_wrong')], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    /**
     * @return array{employee: array<string, mixed>, days: array<int, array<string, mixed>>}
     */
    private function buildAttendanceHistoryPayload(
        EmployeeDetail $employee,
        Carbon $from,
        Carbon $to,
        bool $forAdmin = false,
        bool $includeEmptyDays = false
    ): array {
        $nowTz = Carbon::now(EmployeeAttendanceToday::TIMEZONE);
        $todayStr = EmployeeAttendanceToday::todayDateString();

        if ($includeEmptyDays && $to->gt($nowTz)) {
            $to = $nowTz->copy()->endOfDay();
        }

        $fromStr = $from->toDateString();
        $toStr = $to->toDateString();

        $scanDates = EmployeeAttendanceScan::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('work_date', [$fromStr, $toStr])
            ->distinct()
            ->pluck('work_date')
            ->map(fn ($d) => $d instanceof Carbon ? $d->format('Y-m-d') : (string) $d);

        $attDates = EmployeeAttendance::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$fromStr, $toStr])
            ->pluck('date')
            ->map(fn ($d) => $d instanceof Carbon ? $d->format('Y-m-d') : (string) $d);

        if ($includeEmptyDays) {
            $periodDates = [];
            foreach (\Carbon\CarbonPeriod::create($fromStr, $toStr) as $date) {
                $periodDates[] = $date->format('Y-m-d');
            }
            $allDates = collect($periodDates);
        } else {
            $allDates = $scanDates->merge($attDates)->unique()->sort()->values();
        }

        $overtimeByAttendanceId = collect();
        if ($forAdmin) {
            $attendanceIds = EmployeeAttendance::query()
                ->where('employee_id', $employee->id)
                ->whereBetween('date', [$fromStr, $toStr])
                ->pluck('id');
            if ($attendanceIds->isNotEmpty()) {
                $overtimeByAttendanceId = \App\Models\EmployeeAttendanceOvertimeRequest::query()
                    ->whereIn('employee_attendance_id', $attendanceIds)
                    ->orderByDesc('id')
                    ->get()
                    ->unique('employee_attendance_id')
                    ->keyBy('employee_attendance_id');
            }
        }

        $adjustmentsByDate = $forAdmin
            ? EmployeeAttendanceAdjustment::query()
                ->with('editor:id,name')
                ->where('employee_id', $employee->id)
                ->whereBetween('work_date', [$fromStr, $toStr])
                ->orderBy('id')
                ->get()
                ->groupBy(fn (EmployeeAttendanceAdjustment $adjustment) => $adjustment->work_date?->toDateString())
            : collect();

        /** @var AttendanceSalaryService $salaryService */
        $salaryService = app(AttendanceSalaryService::class);
        $expectedMinutes = (int) (($salaryService->calculateDailyOvertime($employee, 0))['required_minutes']);
        $weeklyDaysOff = $salaryService->effectiveWeeklyDaysOff($employee);

        $days = [];

        foreach ($allDates as $dateStr) {
            $dayScans = EmployeeAttendanceScan::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', $dateStr)
                ->orderBy('id')
                ->get();

            $legacy = EmployeeAttendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', $dateStr)
                ->first();

            $isWeeklyDayOff = in_array(strtolower(Carbon::parse($dateStr)->format('l')), $weeklyDaysOff, true);

            if ($dayScans->isEmpty() && ! $legacy) {
                if (! $includeEmptyDays) {
                    continue;
                }

                $emptyExpectedMinutes = $isWeeklyDayOff ? 0 : $expectedMinutes;
                $days[] = [
                    'date' => $dateStr,
                    'source' => null,
                    'first_check_in' => null,
                    'first_check_in_server' => null,
                    'first_check_in_source' => null,
                    'last_check_out' => null,
                    'last_check_out_server' => null,
                    'last_check_out_source' => null,
                    'missing_checkout' => false,
                    'currently_in' => false,
                    'worked_minutes' => 0,
                    'worked_minutes_live' => false,
                    'away_minutes' => 0,
                    'expected_work_minutes' => $emptyExpectedMinutes,
                    'on_time' => null,
                    'overtime_minutes' => 0,
                    'contract_overtime_minutes' => 0,
                    'segments' => [],
                    'scans' => [],
                    'overtime_request_id' => null,
                    'overtime_request_status' => null,
                    'overtime_requested_minutes' => 0,
                    'overtime_approved_minutes' => null,
                    'can_edit_day' => $forAdmin,
                    'can_edit_day_reason' => null,
                    'attendance_status' => $isWeeklyDayOff ? 'weekly_day_off' : 'absent',
                    'is_weekly_off' => $isWeeklyDayOff,
                    'weekly_off_worked' => false,
                    'attendance_status_label' => $isWeeklyDayOff ? 'إجازة أسبوعية' : 'عدم حضور',
                    'worked_hours' => $salaryService->formatHours(0),
                    'worked_duration' => $salaryService->formatDuration(0),
                    'worked_minutes_value' => 0,
                    'required_minutes_value' => $emptyExpectedMinutes,
                    'normal_minutes_value' => 0,
                    'overtime_minutes_value' => 0,
                    'required_hours' => $salaryService->formatHours($emptyExpectedMinutes),
                    'normal_hours' => $salaryService->formatHours(0),
                    'overtime_hours' => $salaryService->formatHours(0),
                    'normal_salary' => number_format(0, 2, '.', ''),
                    'overtime_salary' => number_format(0, 2, '.', ''),
                    'total_salary' => number_format(0, 2, '.', ''),
                ];
                continue;
            }

            $workedMinutes = 0;
            $awayMinutes = 0;
            $segments = [];
            $scansOut = [];
            $firstCheckIn = null;
            $lastCheckOut = null;
            $firstInScan = null;
            $lastOutScan = null;
            $currentlyIn = false;

            if ($dayScans->isNotEmpty()) {
                $awayMinutes = EmployeeAttendanceScan::computeAwayMinutes($dayScans);

                foreach ($dayScans as $s) {
                    $scansOut[] = AttendanceScanPresenter::scanToApi($s);
                }

                $firstInScan = $dayScans->firstWhere('direction', 'in');
                $firstCheckIn = $firstInScan?->scanned_at;

                $lastOutScan = $dayScans->where('direction', 'out')->last();
                $lastCheckOut = $lastOutScan?->scanned_at;

                $lastScan = $dayScans->last();
                $currentlyIn = $lastScan && $lastScan->direction === 'in' && $dateStr === $todayStr;

                if ($legacy?->left_at) {
                    $legacyCheckOut = Carbon::parse($dateStr.' '.$legacy->left_at);
                    if (! $lastCheckOut || $legacyCheckOut->gt(Carbon::parse($lastCheckOut))) {
                        $lastCheckOut = $legacyCheckOut;
                    }
                    $currentlyIn = false;
                }

                $useLiveMinutes = $dateStr === $todayStr && $currentlyIn;
                $workedMinutes = $useLiveMinutes
                    ? EmployeeAttendanceScan::computeWorkedMinutesAsOf($dayScans, $nowTz)
                    : EmployeeAttendanceScan::computeWorkedMinutes($dayScans);

                $pendingIn = null;
                foreach ($dayScans as $s) {
                    if ($s->direction === 'in') {
                        $pendingIn = $s;
                    } elseif ($s->direction === 'out' && $pendingIn !== null) {
                        $segments[] = AttendanceScanPresenter::segmentToApi(
                            $pendingIn,
                            $s,
                            (int) (Carbon::parse($pendingIn->scanned_at)->diffInMinutes(Carbon::parse($s->scanned_at), true)),
                        );
                        $pendingIn = null;
                    }
                }
                if ($pendingIn !== null) {
                    $openMinutes = $useLiveMinutes
                        ? (int) (Carbon::parse($pendingIn->scanned_at)->diffInMinutes($nowTz, true))
                        : null;
                    $segments[] = AttendanceScanPresenter::segmentToApi(
                        $pendingIn,
                        null,
                        $openMinutes,
                        true,
                    );
                }
            } elseif ($legacy) {
                $workedMinutes = (int) ($legacy->worked_minutes ?? 0);
                if ($legacy->arrived_at) {
                    $firstCheckIn = Carbon::parse($dateStr.' '.$legacy->arrived_at);
                }
                if ($legacy->left_at) {
                    $lastCheckOut = Carbon::parse($dateStr.' '.$legacy->left_at);
                }
                $currentlyIn = $legacy->arrived_at && ! $legacy->left_at;
                if ($currentlyIn && $dateStr === $todayStr && $legacy->arrived_at) {
                    $workedMinutes = max(
                        $workedMinutes,
                        (int) (Carbon::parse($dateStr.' '.$legacy->arrived_at)->diffInMinutes($nowTz, true))
                    );
                }
                if ($legacy->arrived_at && $legacy->left_at) {
                    $segments[] = [
                        'check_in_at' => Carbon::parse($dateStr.' '.$legacy->arrived_at)->toIso8601String(),
                        'check_out_at' => Carbon::parse($dateStr.' '.$legacy->left_at)->toIso8601String(),
                        'worked_minutes' => $workedMinutes,
                    ];
                }
            }

            $actualWorkedMinutes = $workedMinutes;
            $actualLastCheckOut = $lastCheckOut ? Carbon::parse($lastCheckOut) : null;
            $calculatedLastCheckOut = $actualLastCheckOut
                ? $salaryService->countedCheckoutAt($employee, $dateStr, $actualLastCheckOut)
                : null;
            $overtimeGraceMinutes = $salaryService->overtimeGraceMinutesForDate($dateStr);
            if ($actualLastCheckOut && $calculatedLastCheckOut && ! $calculatedLastCheckOut->equalTo($actualLastCheckOut)) {
                $workedMinutes = max(0, $workedMinutes - (int) ($calculatedLastCheckOut->diffInMinutes($actualLastCheckOut, true)));
            }

            $onTime = null;
            if ($employee->start_work_time && $firstCheckIn) {
                $scheduledStart = Carbon::parse($dateStr.' '.$employee->start_work_time);
                $onTime = $firstCheckIn->lte($scheduledStart);
            }

            $actualWorkedMinutes = $workedMinutes;
            $actualLastCheckOut = $lastCheckOut ? Carbon::parse($lastCheckOut) : null;
            $calculatedLastCheckOut = $actualLastCheckOut
                ? $salaryService->countedCheckoutAt($employee, $dateStr, $actualLastCheckOut)
                : null;
            $overtimeGraceMinutes = $salaryService->overtimeGraceMinutesForDate($dateStr);
            if ($actualLastCheckOut && $calculatedLastCheckOut && ! $calculatedLastCheckOut->equalTo($actualLastCheckOut)) {
                $workedMinutes = max(0, $workedMinutes - (int) ($calculatedLastCheckOut->diffInMinutes($actualLastCheckOut, true)));
            }

            $financialBaseAttendance = $legacy;
            // If scans exist but the daily row isn't flushed yet (should be rare),
            // still compute projections from live totals.
            $financial = $this->buildAttendanceDayFinancialFields($financialBaseAttendance, $employee, (int) $workedMinutes);

            // ── حساب الأوفر تايم بشكل صحيح ── (legacy KPI: minutes after scheduled end)
            // Kept as an extra field so old dashboards don't lose context.
            $scheduleOvertimeMinutes = 0;
            if ($employee->end_work_time) {
                $scheduledEnd = Carbon::parse($dateStr.' '.$employee->end_work_time);

                $lastMoment = null;
                if ($currentlyIn) {
                    $lastMoment = Carbon::now();
                } elseif ($lastCheckOut) {
                    $lastMoment = Carbon::parse($lastCheckOut);
                }

                if ($lastMoment && $lastMoment->gt($scheduledEnd)) {
                    $scheduleOvertimeMinutes = (int) $scheduledEnd->diffInMinutes($lastMoment);
                }
            }

            $firstCheckInApi = AttendanceScanPresenter::checkInSummary($firstInScan ?? null);
            $lastCheckOutApi = AttendanceScanPresenter::checkInSummary($lastOutScan ?? null);

            $overtimeRequest = ($legacy && $forAdmin)
                ? $overtimeByAttendanceId->get($legacy->id)
                : null;

            $days[] = array_merge([
                'date' => $dateStr,
                'source' => $dayScans->isNotEmpty()
                    ? (string) ($dayScans->contains(fn ($s) => ($s->source ?? '') === 'fingerprint')
                        ? 'fingerprint'
                        : ($legacy?->source ?? 'qr'))
                    : ((string) ($legacy?->source ?? 'manual')),
                'first_check_in' => $firstCheckIn?->toIso8601String(),
                'first_check_in_server' => $firstCheckInApi['server_at'] ?? null,
                'first_check_in_source' => $firstInScan?->source,
                'last_check_out' => $lastCheckOut?->toIso8601String(),
                'actual_check_out' => $actualLastCheckOut?->toIso8601String(),
                'calculated_check_out' => $calculatedLastCheckOut?->toIso8601String(),
                'actual_worked_minutes' => $actualWorkedMinutes,
                'calculated_worked_minutes' => $workedMinutes,
                'overtime_grace_minutes' => $overtimeGraceMinutes,
                'last_check_out_server' => $lastCheckOutApi['server_at'] ?? null,
                'last_check_out_source' => $lastOutScan?->source,
                // Auto-checkout mark (employee forgot to check out; system closed the day).
                'missing_checkout' => (bool) ($legacy?->missing_checkout ?? false),
                'currently_in' => $currentlyIn,
                'worked_minutes' => $workedMinutes,
                'worked_minutes_live' => ($dateStr === $todayStr && $currentlyIn),
                'away_minutes' => $awayMinutes,
                'expected_work_minutes' => $isWeeklyDayOff ? 0 : $expectedMinutes,
                'on_time' => $onTime,
                // Back-compat: old meaning (after scheduled end). New contract-based overtime is in *_hours fields.
                'overtime_minutes' => $scheduleOvertimeMinutes,
                'contract_overtime_minutes' => (int) ($financial['overtime_minutes_value'] ?? 0),
                'segments' => $segments,
                'scans' => $scansOut,
                'overtime_request_id' => $overtimeRequest ? (int) $overtimeRequest->id : null,
                'overtime_request_status' => $overtimeRequest ? (string) $overtimeRequest->status : null,
                'overtime_requested_minutes' => $overtimeRequest
                    ? (int) $overtimeRequest->requested_minutes
                    : 0,
                'overtime_approved_minutes' => $overtimeRequest && $overtimeRequest->approved_minutes !== null
                    ? (int) $overtimeRequest->approved_minutes
                    : null,
                'can_edit_day' => $forAdmin && ! $currentlyIn,
                'can_edit_day_reason' => $currentlyIn ? 'shift_open' : null,
                'is_weekly_off' => $isWeeklyDayOff,
                'weekly_off_worked' => $isWeeklyDayOff,
                'attendance_status' => $isWeeklyDayOff ? 'present_on_weekly_day_off' : 'present',
                'attendance_status_label' => $isWeeklyDayOff ? 'حضور في يوم عطلة رسمية' : 'حضور',
                'adjustments' => ($adjustmentsByDate->get($dateStr) ?? collect())
                    ->map(fn (EmployeeAttendanceAdjustment $adjustment) => [
                        'id' => (int) $adjustment->id,
                        'before_values' => $adjustment->before_values ?? [],
                        'after_values' => $adjustment->after_values ?? [],
                        'edited_by' => $adjustment->edited_by ? (int) $adjustment->edited_by : null,
                        'edited_by_name' => $adjustment->editor?->name,
                        'source' => (string) $adjustment->source,
                        'note' => $adjustment->note,
                        'created_at' => $adjustment->created_at?->toIso8601String(),
                    ])
                    ->values()
                    ->all(),
            ], $financial);
        }

        $summaryMonth = $to->month === $from->month && $to->year === $from->year
            ? $from->copy()
            : $to->copy();

        $periodMonthly = $salaryService->calculateMonthlyOvertime(
            $employee,
            $summaryMonth->copy()->startOfMonth(),
            null
        );

        // If the filtered range doesn't cover the full calendar month used for `monthly_*`, prorate required minutes for `range_*`.
        $monthDays = max(1, (int) $summaryMonth->daysInMonth);
        $overlapStart = max($summaryMonth->copy()->startOfMonth()->startOfDay(), $from->copy()->startOfDay());
        $overlapEnd = min($summaryMonth->copy()->endOfMonth()->startOfDay(), $to->copy()->startOfDay());
        $overlapDays = ($overlapEnd->lt($overlapStart)) ? 0 : ((int) $overlapStart->diffInDays($overlapEnd) + 1);
        $proration = $monthDays > 0 ? min(1, $overlapDays / $monthDays) : 1;

        $monthlyWorkedInRange = (int) array_sum(array_map(
            fn (array $dayRow) => (int) ($dayRow['worked_minutes'] ?? 0),
            $days
        ));
        // The PDF/payroll summary must use the financial minutes already resolved
        // for every day. In particular, overtime_minutes_value reflects the
        // approved overtime policy; recomputing overtime as worked - required at
        // month level discards approved daily overtime when other days are short.
        $rangeNormalMinutes = (int) array_sum(array_map(
            fn (array $dayRow) => (int) ($dayRow['normal_minutes_value'] ?? 0),
            $days
        ));
        $rangeOvertimeMinutes = (int) array_sum(array_map(
            fn (array $dayRow) => (int) ($dayRow['overtime_minutes_value'] ?? 0),
            $days
        ));
        $monthlyRequiredProrated = $includeEmptyDays
            ? ((int) $salaryService->countEmployeeWorkingDaysBetween($employee, $from, $to) * $expectedMinutes)
            : (int) round($periodMonthly['monthly_required_minutes'] * $proration);

        $monthlySalary = $salaryService->calculateSalary(
            $employee,
            max(0, $rangeNormalMinutes),
            max(0, $rangeOvertimeMinutes)
        );

        $monthlyNormalMinutes = max(0, min((int) $periodMonthly['monthly_worked_minutes'], (int) $periodMonthly['monthly_required_minutes']));
        $monthlyOverMinutes = max(0, (int) $periodMonthly['monthly_overtime_minutes']);
        $monthlySalaryFull = $salaryService->calculateSalary($employee, $monthlyNormalMinutes, $monthlyOverMinutes);

        $checkoutService = app(\App\Services\EmployeeAttendanceCheckoutService::class);

        return [
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->user?->name,
                'start_work_time' => $employee->start_work_time,
                'number_of_work_hours' => $employee->number_of_work_hours,
                'hour_work_price' => number_format((float) ($employee->hour_work_price ?? 0), 2, '.', ''),
                'currently_in_today' => $checkoutService->isCurrentlyIn((int) $employee->id),
                'weekly_days_off' => collect(is_array($employee->weekly_days_off) ? $employee->weekly_days_off : [])
                    ->filter(fn ($v) => is_string($v))
                    ->map(fn ($v) => strtolower(trim($v)))
                    ->unique()
                    ->values()
                    ->all(),
            ],
            'monthly_summary' => array_merge([
                'month' => $summaryMonth->format('Y-m'),
                'month_start' => $summaryMonth->copy()->startOfMonth()->toDateString(),
                'month_end' => $summaryMonth->copy()->endOfMonth()->toDateString(),
                'weekly_days_off' => is_array($employee->weekly_days_off) ? array_values($employee->weekly_days_off) : [],
                'required_work_days_in_month' => $periodMonthly['required_work_days_in_month'],
                'monthly_working_days_count' => $periodMonthly['required_work_days_in_month'],
                'monthly_worked_minutes' => $periodMonthly['monthly_worked_minutes'],
                'monthly_required_minutes' => $periodMonthly['monthly_required_minutes'],
                'monthly_overtime_minutes' => $periodMonthly['monthly_overtime_minutes'],
                // Range-aware projections (helps when filtering partial months without breaking callers)
                'range_from' => $fromStr,
                'range_to' => $toStr,
                'range_worked_minutes' => max(0, $monthlyWorkedInRange),
                'range_required_minutes' => max(0, $monthlyRequiredProrated),
                'range_overtime_minutes' => max(0, $rangeOvertimeMinutes),
                'range_worked_hours' => $salaryService->formatHours(max(0, $monthlyWorkedInRange)),
                'range_required_hours' => $salaryService->formatHours(max(0, $monthlyRequiredProrated)),
                'range_normal_hours' => $salaryService->formatHours(max(0, $rangeNormalMinutes)),
                'range_overtime_hours' => $salaryService->formatHours(max(0, $rangeOvertimeMinutes)),
                'range_normal_salary' => number_format((float) $monthlySalary['normal_salary'], 2, '.', ''),
                'range_overtime_salary' => number_format((float) $monthlySalary['overtime_salary'], 2, '.', ''),
                'range_total_salary' => number_format((float) $monthlySalary['total_salary'], 2, '.', ''),
            ], [
                'monthly_worked_hours' => $salaryService->formatHours((int) $periodMonthly['monthly_worked_minutes']),
                'monthly_required_hours' => $salaryService->formatHours((int) $periodMonthly['monthly_required_minutes']),
                'monthly_normal_hours' => $salaryService->formatHours(min(
                    (int) $periodMonthly['monthly_worked_minutes'],
                    (int) $periodMonthly['monthly_required_minutes']
                )),
                'monthly_overtime_hours' => $salaryService->formatHours((int) $periodMonthly['monthly_overtime_minutes']),
                'normal_salary' => number_format((float) $monthlySalaryFull['normal_salary'], 2, '.', ''),
                'overtime_salary' => number_format((float) $monthlySalaryFull['overtime_salary'], 2, '.', ''),
                'total_salary' => number_format((float) $monthlySalaryFull['total_salary'], 2, '.', ''),
            ]),
            'days' => $days,
        ];
    }

    public function viewTest(){
        $permissions = Permission::all();
        $employee = EmployeeDetail::findOrFail(2);

        $permissionIds = EmployeePermission::where('employee_id', $employee->id)
            ->pluck('permission_id')
            ->toArray();
        return view('test',compact('permissions','employee','permissionIds'));
    }




}
