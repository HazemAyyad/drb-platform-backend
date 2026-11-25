<?php

namespace App\Jobs;

use App\Tenancy\Runtime\TaskRuns;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class RunTenantTask implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 1800;

    public function __construct(public readonly string $storeId, public readonly string $runId)
    {
        $this->onConnection('platform')->onQueue('tenant-runtime');
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(TaskRuns $runs): void
    {
        $runs->execute($this->storeId, $this->runId);
    }

    public function failed(?\Throwable $error): void
    {
        DB::connection('platform')->table('platform_task_runs')->where('id', $this->runId)->where('store_id', $this->storeId)
            ->whereNotIn('status', ['succeeded', 'unknown', 'blocked'])
            ->update(['status' => 'failed', 'error_code' => 'runtime_queue_exhausted', 'finished_at' => now(), 'updated_at' => now()]);
    }
}
