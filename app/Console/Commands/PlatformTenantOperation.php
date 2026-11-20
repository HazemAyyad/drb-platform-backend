<?php

namespace App\Console\Commands;

use App\Models\Platform\TenantOperationRun;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\TenantBackup;
use App\Tenancy\Operations\TenantOperations;
use Illuminate\Console\Command;

class PlatformTenantOperation extends Command
{
    protected $signature = 'platform:tenant {action : provision|migrate|backup|restore|retry|status|prune}
        {store : Store UUID} {--key= : Idempotency key} {--owner= : Existing platform owner UUID}
        {--backup= : Backup run UUID for isolated restore} {--run= : Existing run UUID for retry/status}
        {--force : Confirm local operator intent}';

    protected $description = 'Queue explicit tenant maintenance; restores always create an isolated sandbox';

    public function handle(TenantOperations $operations): int
    {
        try {
            $operations->configured();
            $action = $this->argument('action');
            $store = $this->argument('store');
            if ($action === 'status') {
                $run = TenantOperationRun::where('store_id', $store)->findOrFail($this->option('run'));
                $this->line(json_encode($run->only(['id', 'store_id', 'kind', 'status', 'step', 'attempts', 'error_code', 'details', 'pruned_at']), JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }
            if (! $this->option('force')) {
                throw new OperationFailed('explicit_force_required');
            }
            if ($action === 'prune') {
                $count = app(StoreOperationLock::class)->run($store, fn () => app(TenantBackup::class)->prune($store));
                $this->info('Expired artifacts removed: '.$count);

                return self::SUCCESS;
            }
            $run = $action === 'retry'
                ? TenantOperationRun::where('store_id', $store)->findOrFail($this->option('run'))
                : $operations->request($action, $store, (string) $this->option('key'), $this->option('owner'), $this->option('backup'));
            $operations->enqueue($run);
            $this->info('Operation '.$run->id.'; status '.$run->status.'; queue platform/tenant-operations.');

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error($error instanceof OperationFailed ? $error->getMessage() : 'tenant_command_failed');

            return self::FAILURE;
        }
    }
}
