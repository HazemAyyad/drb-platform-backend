<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Individually audited compatibility routes; original controllers retain validation and calculations. */
final class EmployeeManagementWorkspace
{
    public const READS = [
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
            '~^GET api/payroll/(?:periods|batches|receipts)/[1-9][0-9]{0,17}$~D' => ['Employees Financial View', 'Employees Salary Pay'],
            '~^GET api/employees/[1-9][0-9]{0,17}/activity-logs$~D' => ['Employees Logs View', 'Employees View'],
            '~^GET api/employees/[1-9][0-9]{0,17}/advances$~D' => ['Employees Financial View', 'Employees Orders Manage'],
            '~^GET api/payroll/verify/[a-f0-9]{64}$~D' => [], // original controller checks own receipt or financial permission
        ];
        foreach ($reads as $pattern => $permissions) {
            if (preg_match($pattern, $route)) {
                return ['write' => false, 'permissions' => $permissions];
            }
        }
        if (preg_match('~^POST api/employees/[1-9][0-9]{0,17}/advances$~D', $route)) {
            return ['write' => true, 'permissions' => ['Employees Orders Manage']];
        }

        return null;
    }

    public function authorize(Request $request): void
    {
        $definition = self::definition($request);
        if ($definition === null) {
            throw new TenantAccessDenied('employee_management_route_required');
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
