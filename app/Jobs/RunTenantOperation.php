<?php

namespace App\Jobs;

use App\Models\Platform\TenantOperationRun;
use App\Tenancy\Operations\TenantOperations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunTenantOperation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 1800;

    public function __construct(public readonly string $storeId, public readonly string $runId)
    {
        $this->onConnection('platform')->onQueue('tenant-operations');
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(TenantOperations $operations): void
    {
        $operations->execute($this->storeId, $this->runId);
    }

    public function failed(?\Throwable $error): void
    {
        // An execution error already records its exact safe step. A job that
        // never acquired the store lock still needs a visible terminal state.
        TenantOperationRun::where('id', $this->runId)->where('store_id', $this->storeId)
            ->where('status', 'queued')->update(['status' => 'failed', 'step' => 'queue',
                'error_code' => 'queue_retries_exhausted', 'finished_at' => now()]);
    }
}
