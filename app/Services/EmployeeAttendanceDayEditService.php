<?php

namespace App\Services;

use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceAdjustment;
use App\Models\EmployeeAttendanceOvertimeRequest;
use App\Models\EmployeeAttendanceScan;
use App\Models\EmployeeDetail;
use App\Support\EmployeePendingTasksForToday;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EmployeeAttendanceDayEditService
{
    public function __construct(
        protected AttendanceSalaryService $salaryService,
        protected EmployeeAttendanceOvertimeService $overtimeService
    ) {}

    /**
     * Replace a work day's scans with admin-edited check-in/out and recalculate totals.
     *
     * @return array{attendance: EmployeeAttendance, calculated_overtime_minutes: int}
     */
    public function updateDayTimes(
        EmployeeDetail $employee,
        string $workDate,
        Carbon $checkInAt,
        ?Carbon $checkOutAt = null,
        ?int $editedBy = null,
        bool $preserveBreaks = false,
    ): array {
        $tz = EmployeePendingTasksForToday::TIMEZONE;

        if ($checkInAt->timezone($tz)->toDateString() !== $workDate) {
            throw new \InvalidArgumentException(__('messages.check_in_must_match_work_date'));
        }

        if ($checkOutAt !== null) {
            $checkoutDate = $checkOutAt->timezone($tz)->toDateString();
            $nextDay = $checkInAt->copy()->addDay()->toDateString();
            if ($checkoutDate !== $workDate && (! $preserveBreaks || $checkoutDate !== $nextDay)) {
                throw new \InvalidArgumentException(__('messages.checkout_time_must_match_work_date'));
            }
            if ($checkOutAt->lt($checkInAt)) {
                throw new \InvalidArgumentException(__('messages.checkout_time_before_check_in'));
            }
        }

        return DB::transaction(function () use ($employee, $workDate, $checkInAt, $checkOutAt, $editedBy, $preserveBreaks) {
            $employeeId = (int) $employee->id;
            $beforeAttendance = EmployeeAttendance::query()
                ->where('employee_id', $employeeId)
                ->whereDate('date', $workDate)
                ->first();
            $beforeScans = EmployeeAttendanceScan::query()
                ->where('employee_id', $employeeId)
                ->whereDate('work_date', $workDate)
                ->orderBy('id')
                ->get();
            $beforeValues = $this->snapshot($beforeAttendance, $beforeScans);
            $breakScans = $preserveBreaks && $checkOutAt !== null
                ? $this->preservedBreakScans($beforeScans, $checkInAt, $checkOutAt)
                : collect();
            if ($preserveBreaks && $checkOutAt !== null && EmployeeAttendanceScan::query()->where('employee_id', $employeeId)
                ->whereDate('work_date', '!=', $workDate)->whereBetween('scanned_at', [$checkInAt, $checkOutAt])->exists()) {
                throw new \InvalidArgumentException(__('attendance_corrections.overlapping_shift'));
            }

            EmployeeAttendanceScan::query()
                ->where('employee_id', $employeeId)
                ->whereDate('work_date', $workDate)
                ->delete();

            EmployeeAttendanceScan::create([
                'employee_id' => $employeeId,
                'work_date' => $workDate,
                'scanned_at' => $checkInAt,
                'direction' => 'in',
                'source' => 'admin_edit',
                'server_received_at' => now(),
            ]);

            foreach ($breakScans as $scan) {
                EmployeeAttendanceScan::create($scan->getAttributes());
            }

            if ($checkOutAt !== null) {
                EmployeeAttendanceScan::create([
                    'employee_id' => $employeeId,
                    'work_date' => $workDate,
                    'scanned_at' => $checkOutAt,
                    'direction' => 'out',
                    'source' => 'admin_edit',
                    'server_received_at' => now(),
                ]);
            }

            $allScans = EmployeeAttendanceScan::query()
                ->where('employee_id', $employeeId)
                ->whereDate('work_date', $workDate)
                ->orderBy('id')
                ->get();

            $totalWorked = EmployeeAttendanceScan::computeWorkedMinutes($allScans);
            $countedCheckOutAt = $this->salaryService->countedCheckoutAt($employee, $workDate, $checkOutAt);
            if ($checkOutAt !== null && $countedCheckOutAt !== null && ! $countedCheckOutAt->equalTo($checkOutAt)) {
                $totalWorked = EmployeeAttendanceScan::computeWorkedMinutesAsOf(
                    $allScans->filter(fn ($scan) => $scan->scanned_at->lte($countedCheckOutAt)),
                    $countedCheckOutAt
                );
            }

            $attendance = EmployeeAttendance::firstOrNew([
                'employee_id' => $employeeId,
                'date' => $workDate,
            ]);

            $attendance->source = 'manual';
            $attendance->arrived_at = $checkInAt->format('H:i:s');
            $attendance->left_at = $checkOutAt?->format('H:i:s');
            $attendance->worked_minutes = $totalWorked;
            $attendance->missing_checkout = $checkOutAt === null;

            $daily = $this->salaryService->calculateDailyOvertimeForDate($employee, (int) $totalWorked, $workDate);
            $attendance->required_minutes = $daily['required_minutes'];
            $attendance->normal_minutes = $daily['normal_minutes'];
            $calculatedOvertime = (int) ($daily['overtime_minutes'] ?? 0);
            $attendance->overtime_minutes = $calculatedOvertime;
            $attendance->save();

            if ($checkOutAt !== null && $calculatedOvertime > 0) {
                $latestOvertimeRequest = EmployeeAttendanceOvertimeRequest::query()
                    ->where('employee_attendance_id', $attendance->id)
                    ->orderByDesc('id')
                    ->first();

                if ($latestOvertimeRequest) {
                    $latestOvertimeRequest->update([
                        'status' => EmployeeAttendanceOvertimeRequest::STATUS_APPROVED,
                        'approved_minutes' => $calculatedOvertime,
                        'reviewed_by' => $editedBy ?: null,
                        'reviewed_at' => now(),
                        'admin_note' => 'اعتماد مباشر من تعديل الدوام',
                    ]);
                }
            } elseif ($checkOutAt !== null) {
                EmployeeAttendanceOvertimeRequest::query()
                    ->where('employee_attendance_id', $attendance->id)
                    ->where('status', EmployeeAttendanceOvertimeRequest::STATUS_PENDING)
                    ->update(['status' => EmployeeAttendanceOvertimeRequest::STATUS_REJECTED]);
            }

            $afterValues = $this->snapshot($attendance->fresh(), $allScans);

            $adjustment = EmployeeAttendanceAdjustment::create([
                'employee_attendance_id' => $attendance->id,
                'employee_id' => $employeeId,
                'work_date' => $workDate,
                'before_values' => $beforeValues,
                'after_values' => $afterValues,
                'edited_by' => $editedBy,
                'source' => $preserveBreaks ? 'employee_correction' : 'admin_edit',
            ]);

            app(EmployeeActivityLogger::class)->log(
                $employeeId,
                $editedBy ? \App\Models\User::query()->find($editedBy) : null,
                'attendance',
                'attendance_day_updated',
                'تعديل دوام يوم',
                'تم تعديل دوام يوم '.$workDate,
                $attendance->fresh(),
                null,
                [
                    'work_date' => $workDate,
                    'adjustment_id' => (int) $adjustment->id,
                    'before_values' => $beforeValues,
                    'after_values' => $afterValues,
                ]
            );

            return [
                'attendance' => $attendance->fresh(),
                'calculated_overtime_minutes' => $calculatedOvertime,
            ];
        });
    }

    private function preservedBreakScans(Collection $scans, Carbon $checkIn, Carbon $checkOut): Collection
    {
        $breaks = $scans->values();
        if ($breaks->first()?->direction === 'in') {
            $breaks->shift();
        }
        if ($breaks->last()?->direction === 'out') {
            $breaks->pop();
        }
        $previous = $checkIn;
        foreach ($breaks as $index => $scan) {
            if ($scan->direction !== ($index % 2 === 0 ? 'out' : 'in')
                || $scan->scanned_at->lt($previous) || $scan->scanned_at->gt($checkOut)
                || ($scan->direction === 'in' && $scan->scanned_at->equalTo($checkOut))) {
                throw new \InvalidArgumentException(__('attendance_corrections.conflicting_breaks'));
            }
            $previous = $scan->scanned_at;
        }
        if ($breaks->count() % 2 !== 0) {
            throw new \InvalidArgumentException(__('attendance_corrections.conflicting_breaks'));
        }

        return $breaks;
    }

    private function snapshot(?EmployeeAttendance $attendance, $scans): array
    {
        return [
            'attendance_id' => $attendance?->id,
            'arrived_at' => $attendance?->arrived_at,
            'left_at' => $attendance?->left_at,
            'worked_minutes' => (int) ($attendance?->worked_minutes ?? 0),
            'required_minutes' => (int) ($attendance?->required_minutes ?? 0),
            'normal_minutes' => (int) ($attendance?->normal_minutes ?? 0),
            'overtime_minutes' => (int) ($attendance?->overtime_minutes ?? 0),
            'scans' => collect($scans)->map(fn ($scan) => [
                'scanned_at' => $scan->scanned_at?->toIso8601String(),
                'direction' => $scan->direction,
                'source' => $scan->source,
            ])->values()->all(),
        ];
    }
}
