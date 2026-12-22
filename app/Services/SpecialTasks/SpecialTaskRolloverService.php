<?php

namespace App\Services\SpecialTasks;

use App\Models\SpecialTask;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class SpecialTaskRolloverService
{
    /**
     * Move unfinished special tasks from all ended weeks to the no-date list.
     */
    public function moveEndingWeekToNoDate(?Carbon $asOf = null): int
    {
        $now = ($asOf ?? now('Asia/Hebron'))->copy();
        $weekStart = $now->copy()->startOfWeek(Carbon::SATURDAY);
        $count = 0;

        $eligible = SpecialTask::query()
            ->where('status', 'ongoing')
            ->where('is_canceled', 0)
            ->whereNull('moved_to_no_date_at')
            ->where('start_date', '<', $weekStart->format('Y-m-d H:i:s'));

        (clone $eligible)->select('id', 'start_date')->chunkById(200, function ($tasks) use ($eligible, $now, &$count) {
            foreach ($tasks as $task) {
                $weekEnd = Carbon::parse($task->start_date, $now->timezone)->endOfWeek(Carbon::FRIDAY);
                $count += (clone $eligible)->whereKey($task->id)->where('start_date', $task->start_date)->update([
                    'end_date' => $weekEnd->format('Y-m-d H:i:s'),
                    'moved_to_no_date_at' => $now,
                ]);
            }
        });

        if ($count > 0) {
            Log::info("Moved {$count} unfinished special task(s) to no-date tasks.");
        }

        return $count;
    }
}
