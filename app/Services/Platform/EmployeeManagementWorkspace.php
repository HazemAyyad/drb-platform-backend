<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Models\EmployeeDetail;
use App\Services\EmployeePermissionDelegationService;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Individually audited compatibility routes; original controllers retain validation and calculations. */
final class EmployeeManagementWorkspace
{
    public const READS = [
        'GET api/employee/attendance/weekly-off-import-candidates' => ['Employees Attendance Manage'],
        'GET api/employee/attendance/overtime-requests' => ['Employees Attendance View', 'Employees Orders Manage'],
        'GET api/employees/points/categories' => ['Employees Points View', 'Employees Points Manage'],
        'GET api/employee-points/employees' => ['Employees Points View', 'Employees Points Manage'],
        'GET api/employee-points/reports' => ['Employees Points View', 'Employees Points Manage'],
        'GET api/employee-reward-rules' => [],
        'GET api/employee-point-categories' => [],
        'GET api/employee-point-rules' => ['Employees Points View', 'Employees Points Manage'],
        'GET api/admin/users' => [],
        'GET api/employee-reminders' => ['Employee Tasks'],
        'GET api/admin/employee-suggestions' => ['Projects and Purchases Management'],
        'GET api/employees' => ['Employees View', 'Employees Create', 'Employee Tasks'],
        'GET api/employees/suspended' => ['Employees View', 'Employees Delete'],
        'GET api/all/permissions' => ['Employees View', 'Employees Create', 'Employees Permissions View', 'Employees Permissions Manage'],
        'POST api/employee/permissions' => ['Employees View', 'Employees Edit Basic', 'Employees Delete', 'Employees Permissions View', 'Employees Permissions Manage'],
        'GET api/working/times' => ['Employees Attendance View'],
        'GET api/financial/dues' => ['Employees Financial View'],
        'POST api/show/employee/financial/details' => ['Employees Financial View'],
        'POST api/get/employee/financial/data/report' => ['Employees Financial View'],
        'GET api/employee/logs' => ['Employees Logs View'],
        'GET api/employee/attendance/history' => ['Employees Attendance View'],
        'GET api/admin/attendance-corrections' => ['Employees Attendance Manage'],
        'GET api/employee-attendance/reports' => ['Employees Attendance View'],
        'GET api/payroll/employees' => ['Employees Financial View', 'Employees Salary Pay'],
        'GET api/payroll/boxes' => ['Employees Salary Pay'],
        'POST api/payroll/preview' => ['Employees Financial View', 'Employees Salary Pay'],
        'GET api/payroll/periods' => ['Employees Financial View', 'Employees Salary Pay'],
        'GET api/payroll/report' => ['Employees Financial View', 'Employees Salary Pay'],
        'GET api/employee/completed/tasks' => ['Employee Tasks'],
        'GET api/employee/ongoing/tasks' => ['Employee Tasks'],
        'GET api/employee/canceled/tasks' => ['Employee Tasks'],
        'GET api/employee/paused/tasks' => ['Employee Tasks'],
        'GET api/employee/task/performance' => ['Employee Tasks'],
    ];

    public const WRITES = [
        'POST api/employee/attendance/import-weekly-off-day' => ['Employees Attendance Manage'],
        'POST api/employee-reward-rules' => ['Employees Rewards Rules Manage'],
        'POST api/employee-point-categories' => ['Employees Points Manage'],
        'POST api/employee-point-rules' => ['Employees Points Manage'],
        'POST api/employee-point-rules/run' => ['Employees Points Manage'],
        'POST api/employee-reminders' => ['Employee Tasks'],
        'POST api/permissions/grant-policy' => [],
        'POST api/create/employee' => ['Employees Create'],
        'POST api/edit/employee' => ['Employees Edit Basic'],
        'POST api/employee/change-password' => ['Employees Password Manage'],
        'POST api/delete/employee' => ['Employees Delete'],
        'POST api/suspend/employee' => ['Employees Delete'],
        'POST api/restore/suspended/employee' => ['Employees Delete'],
        'POST api/create/employee/task' => ['Employee Tasks'],
        'POST api/create/employee/task/v2' => ['Employee Tasks'],
        'POST api/edit/employee/task' => ['Employee Tasks'],
        'POST api/employee/task/pause' => ['Employee Tasks'],
        'POST api/cancel/employee/task' => ['Employee Tasks'],
        'POST api/restore/employee/task' => ['Employee Tasks'],
        'POST api/cancel/employee/task/with/repetition' => ['Employee Tasks'],
        'POST api/payroll/pay' => ['Employees Salary Pay'],
        'POST api/pay/employee/salary' => ['Employees Salary Pay'],
    ];

    public static function definition(Request $request): ?array
    {
        $route = $request->method().' '.$request->path();
        if (isset(self::READS[$route])) {
            return ['write' => false, 'permissions' => self::READS[$route]];
        }
        if (isset(self::WRITES[$route])) {
            return ['write' => true, 'permissions' => self::WRITES[$route]];
        }
        $reads = [
            '~^GET api/employees/[1-9][0-9]{0,17}/(?:points/(?:logs|monthly-summary)|point-rule-overrides)$~D' => ['Employees Points View', 'Employees Points Manage'],
            '~^GET api/employee-reminders/[1-9][0-9]{0,17}/history$~D' => ['Employee Tasks'],
            '~^GET api/payroll/(?:periods|batches|receipts)/[1-9][0-9]{0,17}$~D' => ['Employees Financial View', 'Employees Salary Pay'],
            '~^GET api/employees/[1-9][0-9]{0,17}/activity-logs$~D' => ['Employees Logs View', 'Employees View'],
            '~^GET api/employees/[1-9][0-9]{0,17}/advances$~D' => ['Employees Financial View', 'Employees Orders Manage'],
            '~^GET api/employees/[1-9][0-9]{0,17}/permission-context$~D' => [],
            '~^GET api/payroll/verify/[a-f0-9]{64}$~D' => [], // original controller checks own receipt or financial permission
        ];
        foreach ($reads as $pattern => $permissions) {
            if (preg_match($pattern, $route)) {
                return ['write' => false, 'permissions' => $permissions];
            }
        }
        if (preg_match('~^(?:PUT|DELETE) api/employee-reward-rules/[1-9][0-9]{0,17}$~D', $route)) {
            return ['write' => true, 'permissions' => ['Employees Rewards Rules Manage']];
        }
        if (preg_match('~^(?:POST api/admin/employees/[1-9][0-9]{0,17}/attendance/manual-checkout|PUT api/admin/employees/[1-9][0-9]{0,17}/attendance/day|POST api/admin/attendance-corrections/[1-9][0-9]{0,17}/review)$~D', $route)) {
            return ['write' => true, 'permissions' => ['Employees Attendance Manage']];
        }
        if (preg_match('~^POST api/employee/attendance/overtime-requests/[1-9][0-9]{0,17}/(?:approve|reject)$~D', $route)) {
            return ['write' => true, 'permissions' => ['Employees Attendance Manage', 'Employees Orders Manage']];
        }
        if (preg_match('~^(?:(?:PUT|DELETE) api/employee-point-(?:categories|rules)/[1-9][0-9]{0,17}|POST api/employee-point-rules/[1-9][0-9]{0,17}/run|POST api/employees/[1-9][0-9]{0,17}/(?:points/(?:add|deduct)|point-rule-overrides)|DELETE api/employees/[1-9][0-9]{0,17}/point-rule-overrides/[1-9][0-9]{0,17})$~D', $route)) {
            return ['write' => true, 'permissions' => ['Employees Points Manage']];
        }
        if (preg_match('~^(?:PUT|DELETE) api/employee-reminders/[1-9][0-9]{0,17}$~D', $route)) {
            return ['write' => true, 'permissions' => ['Employee Tasks']];
        }
        if (preg_match('~^PUT api/admin/employee-suggestions/[1-9][0-9]{0,17}$~D', $route)) {
            return ['write' => true, 'permissions' => ['Projects and Purchases Management']];
        }
        if (preg_match('~^POST api/employees/[1-9][0-9]{0,17}/advances$~D', $route)) {
            return ['write' => true, 'permissions' => ['Employees Orders Manage']];
        }
        if (preg_match('~^PATCH api/(?:employees/[1-9][0-9]{0,17}/permissions|admin/employees/[1-9][0-9]{0,17}/permission-delegation)$~D', $route)) {
            return ['write' => true, 'permissions' => []];
        }

        return null;
    }

    public function authorize(Request $request): void
    {
        $definition = self::definition($request);
        if ($definition === null) {
            throw new TenantAccessDenied('employee_management_route_required');
        }
        if (in_array($request->path(), ['api/admin/users', 'api/permissions/grant-policy'], true) || str_ends_with($request->path(), '/permission-delegation')) {
            if ($request->user()->type !== 'admin') {
                throw new TenantAccessDenied('employee_permissions_admin_required');
            }
        } elseif (preg_match('~^api/employees/([1-9][0-9]{0,17})/(?:permission-context|permissions)$~D', $request->path(), $parts)) {
            $target = EmployeeDetail::findOrFail((int) $parts[1]);
            $service = app(EmployeePermissionDelegationService::class);
            if (! $service->actorCanDelegate($request->user()) || ! $service->actorCanAccessTarget($request->user(), $target)) {
                throw new TenantAccessDenied('employee_permissions_delegation_required');
            }
        }
        $permissions = $definition['permissions'];
        $this->check($request, $permissions);
        if (in_array($request->path(), ['api/edit/employee/task', 'api/employee/task/pause'], true)) {
            $this->check($request, ['Edit Employee Task']);
        }
    }

    private function check(Request $request, array $permissions): void
    {
        if ($permissions === []) {
            return;
        }
        $response = app(CheckPermission::class)->handle($request, fn () => response('', 204), ...$permissions);
        if ($response->getStatusCode() !== 204) {
            throw new TenantAccessDenied('employee_management_permission_required');
        }
    }
}
