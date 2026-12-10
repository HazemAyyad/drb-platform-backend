<?php

namespace App\Tenancy\Operations;

use App\Jobs\RunTenantOperation;
use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\StoreBranding;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\Subscription;
use App\Models\Platform\TenantDatabaseResource;
use App\Models\Platform\TenantOperationRun;
use App\Models\User;
use App\Services\Platform\PlatformAudit;
use App\Support\Platform\PlatformDatabase;
use App\Tenancy\TenantContext;
use Database\Seeders\TenantBaselineSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

final class TenantOperations
{
    public function request(string $kind, string $storeId, string $key, ?string $ownerId = null, ?string $backupId = null): TenantOperationRun
    {
        $this->configured();

        return $this->register($kind, $storeId, $key, $ownerId, $backupId);
    }

    public function canQueueOrganizationProvision(): bool
    {
        return config('platform.mode') === 'platform'
            && config('tenant_operations.enabled')
            && match (config('tenant_operations.provisioner', 'mysql')) {
                'hostinger' => app(HostingerTenantDatabase::class)->configured(),
                'mysql' => filled(config('tenant_operations.host'))
                    && filled(config('tenant_operations.username'))
                    && filled(config('tenant_operations.password')),
                default => false,
            };
    }

    public function queueOrganizationProvision(string $storeId, string $key, string $ownerId): TenantOperationRun
    {
        if (! $this->canQueueOrganizationProvision()) {
            throw new OperationFailed('organization_provisioner_unavailable');
        }
        $this->requireEnabled();

        return DB::connection('platform')->transaction(function () use ($storeId, $key, $ownerId) {
            $run = $this->register('provision', $storeId, $key, $ownerId, null);
            if ($run->wasRecentlyCreated || $run->status === 'failed') {
                $run->update(['status' => 'queued', 'error_code' => null, 'finished_at' => null]);
                // The database queue uses the same platform connection as the run.
                Bus::dispatch((new RunTenantOperation($storeId, $run->id))->beforeCommit());
            }

            return $run;
        });
    }

    private function register(string $kind, string $storeId, string $key, ?string $ownerId, ?string $backupId): TenantOperationRun
    {
        if (! in_array($kind, ['provision', 'migrate', 'backup', 'restore'], true)
            || ! preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $key)) {
            throw new OperationFailed('invalid_operation_request');
        }

        return DB::connection('platform')->transaction(function () use ($kind, $storeId, $key, $ownerId, $backupId) {
            $store = Store::with('organization')->lockForUpdate()->findOrFail($storeId);
            $existing = TenantOperationRun::where('store_id', $storeId)->where('kind', $kind)->where('idempotency_key', $key)->first();
            if ($existing) {
                if ($existing->owner_id !== $ownerId || $existing->backup_id !== $backupId) {
                    throw new OperationFailed('idempotency_payload_mismatch');
                }

                return $existing;
            }
            if (TenantOperationRun::where('store_id', $storeId)->whereIn('status', ['queued', 'running', 'failed'])->exists()) {
                throw new OperationFailed('resume_existing_operation_first');
            }
            if ($kind === 'provision') {
                $owner = PlatformUser::find($ownerId);
                if ($store->status !== 'draft' || $store->database_name !== null || $store->organization?->status !== 'active'
                    || ! $owner || $owner->status !== 'active' || $owner->is_super_admin
                    || TenantOperationRun::where('store_id', $storeId)->where('kind', 'provision')->exists()) {
                    throw new OperationFailed('store_not_eligible_for_provisioning');
                }
            } elseif ($kind !== 'restore' && $store->status !== 'active') {
                throw new OperationFailed('active_store_required');
            }
            if ($kind === 'restore') {
                $backup = TenantOperationRun::find($backupId);
                if (! $backup || $backup->kind !== 'backup' || $backup->store_id !== $storeId
                    || $backup->status !== 'succeeded' || $backup->pruned_at) {
                    throw new OperationFailed('invalid_store_backup');
                }
            } elseif ($backupId !== null) {
                throw new OperationFailed('unexpected_backup_identifier');
            }
            $run = TenantOperationRun::create(['store_id' => $storeId, 'kind' => $kind, 'idempotency_key' => $key,
                'owner_id' => $ownerId, 'backup_id' => $backupId]);
            app(PlatformAudit::class)->record('tenant.'.$kind.'_requested', $run, null, ['store_id' => $storeId]);

            return $run;
        });
    }

    public function enqueue(TenantOperationRun $run): void
    {
        $this->configured();
        if ($run->status !== 'succeeded') {
            dispatch(new RunTenantOperation($run->store_id, $run->id));
        }
    }

    public function execute(string $storeId, string $runId): void
    {
        $this->configured();
        if (app(TenantContext::class)->active()) {
            throw new OperationFailed('operation_context_must_be_empty');
        }
        app(StoreOperationLock::class)->run($storeId, function () use ($storeId, $runId): void {
            $run = TenantOperationRun::where('store_id', $storeId)->findOrFail($runId);
            if ($run->status === 'succeeded') {
                return;
            }
            $run->update(['status' => 'running', 'attempts' => $run->attempts + 1,
                'started_at' => now(), 'finished_at' => null, 'error_code' => null]);
            $store = Store::findOrFail($storeId);
            try {
                $this->step($run, 'validate');
                if ($run->kind === 'restore') {
                    $this->step($run, 'allocate_restore_database');
                    $resource = app(TenantDatabaseAllocator::class)->allocate($run);
                    $this->step($run, 'restore_and_verify');
                    $result = app(TenantBackup::class)->restore($run, TenantOperationRun::findOrFail($run->backup_id), $store, $resource);
                } else {
                    $expected = $run->kind === 'provision' ? ['draft', 'provisioning'] : ['active', 'maintenance'];
                    if (! in_array($store->status, $expected, true)) {
                        throw new OperationFailed('store_state_changed');
                    }
                    if ($run->kind === 'provision' && $store->organization?->status !== 'active') {
                        throw new OperationFailed('organization_not_active');
                    }
                    if ($run->kind === 'provision' && str_starts_with($run->idempotency_key, 'organization:')
                        && ! OrganizationMembership::where('organization_id', $store->organization_id)
                            ->where('platform_user_id', $run->owner_id)->where('role', 'owner')->where('status', 'active')->exists()) {
                        throw new OperationFailed('organization_owner_required');
                    }
                    $store->forceFill(['status' => $run->kind === 'provision' ? 'provisioning' : 'maintenance'])->save();
                    $result = match ($run->kind) {
                        'provision' => $this->provision($run, $store),
                        'migrate' => $this->migrate($run, $store),
                        'backup' => $this->backup($run, $store),
                        default => throw new OperationFailed('invalid_operation_kind'),
                    };
                }
                DB::connection('platform')->transaction(function () use ($store, $run, $result): void {
                    if ($run->kind !== 'restore') {
                        $store->forceFill(['status' => 'active'])->save();
                    }
                    $run->fill($result)->fill(['status' => 'succeeded', 'step' => 'complete', 'finished_at' => now()])->save();
                    app(PlatformAudit::class)->record('tenant.'.$run->kind.'_succeeded', $run,
                        null, ['store_id' => $store->id, 'attempts' => $run->attempts]);
                });
            } catch (\Throwable $error) {
                // Do not persist PDO/Process messages, stack arguments or secrets.
                $code = $error instanceof OperationFailed ? $error->getMessage() : class_basename($error);
                if (! preg_match('/^[A-Za-z0-9_]{1,100}$/D', $code)) {
                    $code = 'operation_failed';
                }
                $run->update(['status' => 'failed', 'error_code' => $code, 'finished_at' => now()]);
                app(PlatformAudit::class)->record('tenant.'.$run->kind.'_failed', $run, null,
                    ['store_id' => $store->id, 'step' => $run->step, 'error_code' => $code]);
                Log::warning('tenant.operation_failed', ['store_uuid' => $store->id, 'run_uuid' => $run->id, 'step' => $run->step, 'error_code' => $code]);
                // Resources are retained. Retry the SAME run; no automatic DROP.
                throw new OperationFailed($code);
            }
        });
    }

    public function configured(): void
    {
        if (! app()->runningInConsole()) {
            throw new OperationFailed('tenant_operations_disabled');
        }
        $this->requireEnabled();
    }

    private function requireEnabled(): void
    {
        if (! config('tenant_operations.enabled') || config('platform.mode') !== 'platform') {
            throw new OperationFailed('tenant_operations_disabled');
        }
        PlatformDatabase::assertConfigured();
    }

    private function provision(TenantOperationRun $run, Store $store): array
    {
        $this->step($run, 'allocate_database');
        $resource = app(TenantDatabaseAllocator::class)->allocate($run);
        if ($store->database_name !== null && $store->database_name !== $resource->database_name) {
            throw new OperationFailed('store_database_resource_mismatch');
        }
        $store->forceFill(['database_name' => $resource->database_name, 'connection_config' => $resource->connection_config])->save();
        $result = app(TenantExecution::class)->run($store, function ($connection) use ($store, $run, $resource) {
            app(TenantDatabaseAllocator::class)->assertIdentity($resource, $connection);
            $this->step($run, 'migrations');
            $version = app(TenantMigrator::class)->migrate();
            $this->step($run, 'baseline');
            if (Artisan::call('db:seed', ['--class' => TenantBaselineSeeder::class, '--force' => true]) !== 0) {
                throw new OperationFailed('tenant_baseline_failed');
            }
            $this->step($run, 'owner_projection');
            $owner = PlatformUser::findOrFail($run->owner_id);
            if ($owner->status !== 'active' || $owner->is_super_admin) {
                throw new OperationFailed('owner_not_available');
            }
            $membership = StoreMembership::where('store_id', $store->id)->where('platform_user_id', $owner->id)->first();
            $local = $membership ? User::find($membership->tenant_user_id) : User::where('email', $owner->email)->first();
            if (! $local) {
                $local = User::create(['name' => $owner->name, 'email' => $owner->email,
                    'password' => Hash::make(bin2hex(random_bytes(32))), 'type' => 'admin', 'is_blocked' => false]);
            }
            if ($local->type !== 'admin' || $local->is_blocked) {
                throw new OperationFailed('invalid_local_owner');
            }
            $membership = StoreMembership::firstOrCreate(['platform_user_id' => $owner->id, 'store_id' => $store->id],
                ['tenant_user_id' => $local->id, 'role' => 'owner', 'status' => 'active']);
            if ($membership->role !== 'owner' || $membership->status !== 'active' || $membership->tenant_user_id !== $local->id) {
                throw new OperationFailed('owner_membership_changed');
            }
            OrganizationMembership::firstOrCreate(
                ['organization_id' => $store->organization_id, 'platform_user_id' => $owner->id],
                ['role' => 'owner', 'status' => 'active']);
            $this->step($run, 'storage_and_branding');
            app(TenantFiles::class)->namespace($store->id);
            StoreBranding::firstOrCreate(['store_id' => $store->id], ['display_name' => $store->name]);
            $this->step($run, 'smoke');
            $this->smoke($store);

            return ['details' => $version + ['local_owner_id' => $local->id, 'resource_id' => $resource->id]];
        });

        return $result;
    }

    private function migrate(TenantOperationRun $run, Store $store): array
    {
        $resource = $this->resource($store);

        return app(TenantExecution::class)->run($store, function ($connection) use ($store, $run, $resource) {
            app(TenantDatabaseAllocator::class)->assertIdentity($resource, $connection);
            $this->step($run, 'migrations');
            $version = app(TenantMigrator::class)->migrate();
            $this->step($run, 'smoke');
            $this->smoke($store);

            return ['details' => $version];
        });
    }

    private function backup(TenantOperationRun $run, Store $store): array
    {
        $resource = $this->resource($store);
        app(TenantExecution::class)->run($store, fn ($connection) => app(TenantDatabaseAllocator::class)->assertIdentity($resource, $connection));
        $this->step($run, 'snapshot_and_encrypt');

        return app(TenantBackup::class)->create($run, $store);
    }

    private function resource(Store $store): TenantDatabaseResource
    {
        return TenantDatabaseResource::where('store_id', $store->id)->where('database_name', $store->database_name)->first()
            ?? throw new OperationFailed('managed_database_resource_required');
    }

    private function smoke(Store $store): void
    {
        if (! DB::table('users')->where('type', 'admin')->where('is_blocked', false)->whereNull('deleted_at')->exists()
            || ! DB::table('permissions')->exists() || ! DB::table('app_settings')->exists()
            || ! DB::table('online_store_settings')->where('id', 1)->exists()
            || ! is_dir(app(TenantFiles::class)->namespace($store->id))) {
            throw new OperationFailed('tenant_smoke_failed');
        }
        DB::table('products')->limit(1)->get();
        $date = now($store->timezone)->toDateString();
        if (Subscription::where('store_id', $store->id)->whereIn('status', ['active', 'trial'])
            ->where('starts_at', '<=', $date)->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $date))->count() !== 1) {
            throw new OperationFailed('active_subscription_required');
        }
    }

    private function step(TenantOperationRun $run, string $step): void
    {
        $run->update(['step' => $step]);
        event('tenant.operation.step', [$run->id, $step]);
    }
}
