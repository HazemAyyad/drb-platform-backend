<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceScan;
use App\Models\EmployeeDetail;
use App\Models\EmployeeSalaryPeriod;
use App\Services\EmployeeAttendanceDayEditService;
use App\Support\EmployeeAttendanceToday;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class EmployeeAttendanceCorrectionController extends Controller
{
    private const TABLE = 'employee_attendance_corrections';

    public function mine(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;
        abort_unless($employee && ! $employee->is_suspended, 403);

        return $this->forEmployee((int) $employee->id);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['employee_id' => ['required', 'integer', 'exists:employee_details,id']]);

        return $this->forEmployee((int) $data['employee_id']);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertReady();
        $data = $request->validate([
            'work_date' => ['required', 'date_format:Y-m-d'],
            'check_in' => ['required', 'date_format:H:i'],
            'check_out' => ['required', 'date_format:H:i'],
            'next_day' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $timezone = EmployeeAttendanceToday::TIMEZONE;
        $date = $data['work_date'];
        $in = Carbon::parse($date.' '.$data['check_in'], $timezone);
        $out = Carbon::parse($date.' '.$data['check_out'], $timezone)->addDays((int) $data['next_day']);
        if ($out->lte($in) || $out->gt($in->copy()->addDay()) || $out->gt(Carbon::now($timezone))) {
            throw ValidationException::withMessages(['check_out' => __('attendance_corrections.invalid_times')]);
        }

        return DB::transaction(function () use ($request, $data, $date, $in, $out) {
            $employee = EmployeeDetail::query()->lockForUpdate()->findOrFail($request->user()->employee?->id);
            abort_if($employee->is_suspended, 403);
            $pending = DB::table(self::TABLE)->where('employee_id', $employee->id)
                ->whereDate('work_date', $date)->where('status', 'pending')->exists();
            abort_if($pending, 409, __('attendance_corrections.already_pending'));
            $id = DB::table(self::TABLE)->insertGetId([
                'employee_id' => $employee->id, 'requested_by' => $request->user()->id,
                'work_date' => $date, 'check_in_at' => $in->toDateTimeString(), 'check_out_at' => $out->toDateTimeString(),
                'reason' => $data['reason'], 'before_hash' => $this->snapshot((int) $employee->id, $date),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return response()->json(['status' => 'success', 'id' => $id], 201);
        });
    }

    public function review(Request $request, int $correction, EmployeeAttendanceDayEditService $editor): JsonResponse
    {
        $this->assertReady();
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'review_note' => ['nullable', 'required_if:decision,rejected', 'string', 'max:1000'],
        ]);

        return DB::transaction(function () use ($request, $correction, $editor, $data) {
            $row = DB::table(self::TABLE)->where('id', $correction)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if((int) $row->requested_by === (int) $request->user()->id, 403);
            abort_unless($row->status === 'pending', 409, __('attendance_corrections.already_reviewed'));
            $issued = false;
            if ($data['decision'] === 'approved') {
                $employee = EmployeeDetail::query()->lockForUpdate()->findOrFail($row->employee_id);
                $date = Carbon::parse($row->work_date)->toDateString();
                abort_unless($row->before_hash === $this->snapshot($employee->id, $date), 409, __('attendance_corrections.attendance_changed'));
                $issued = EmployeeSalaryPeriod::query()->where('employee_id', $employee->id)
                    ->whereDate('salary_month', Carbon::parse($date)->startOfMonth()->toDateString())->exists();
                try {
                    $editor->updateDayTimes($employee, $date,
                        Carbon::parse($row->check_in_at, EmployeeAttendanceToday::TIMEZONE),
                        Carbon::parse($row->check_out_at, EmployeeAttendanceToday::TIMEZONE),
                        (int) $request->user()->id, preserveBreaks: true);
                } catch (\InvalidArgumentException $error) {
                    throw ValidationException::withMessages(['attendance' => $error->getMessage()]);
                }
            }
            DB::table(self::TABLE)->where('id', $correction)->update([
                'status' => $data['decision'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
                'review_note' => $data['review_note'] ?? null, 'payroll_issued' => $issued, 'updated_at' => now(),
            ]);

            return response()->json(['status' => 'success', 'payroll_issued' => $issued]);
        });
    }

    private function forEmployee(int $employee): JsonResponse
    {
        $this->assertReady();
        $list = DB::table(self::TABLE)->where('employee_id', $employee)
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('id')->get([
                'id', 'work_date', 'check_in_at', 'check_out_at', 'reason', 'status', 'review_note', 'payroll_issued',
            ]);

        return response()->json(['status' => 'success', 'corrections' => $list]);
    }

    private function assertReady(): void
    {
        abort_unless(Schema::hasTable(self::TABLE), 503, __('attendance_corrections.unavailable'));
    }

    private function snapshot(int $employee, string $date): string
    {
        $attendance = EmployeeAttendance::query()->where('employee_id', $employee)->whereDate('date', $date)->lockForUpdate()->first();
        $scans = EmployeeAttendanceScan::query()->where('employee_id', $employee)->whereDate('work_date', $date)->orderBy('id')->lockForUpdate()->get();

        return hash('sha256', json_encode([$attendance?->getAttributes(), $scans->map->getAttributes()->all()], JSON_THROW_ON_ERROR));
    }
}
