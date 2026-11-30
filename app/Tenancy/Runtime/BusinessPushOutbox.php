<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\Store;
use App\Models\Platform\StoreMembership;
use App\Services\Platform\EmployeeAccountWorkspace;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Only tenant writes occur on the business transaction; central dispatch follows commit. */
final class BusinessPushOutbox
{
    public function users(string $kind, array $localIds, string $title, string $body, array $data = []): int
    {
        try {
            return $this->queueUsers($kind, $localIds, $title, $body, $data);
        } catch (\Throwable $error) {
            app(NotificationRunGuard::class)->failed();
            throw $error;
        }
    }

    private function queueUsers(string $kind, array $localIds, string $title, string $body, array $data): int
    {
        $store = app(TenantContext::class)->store()->id;
        if (! in_array($kind, ['admin', 'customer'], true)) {
            throw new OperationFailed('push_actor_kind_invalid');
        }
        $ids = $kind === 'admin' ? StoreMembership::where('store_id', $store)->where('status', 'active')
            ->whereIn('tenant_user_id', $localIds)->whereIn('role', ['owner', 'manager', 'employee'])->pluck('platform_user_id')->all()
            : array_map('strval', $localIds);
        $devices = DB::connection('platform')->table('platform_push_devices')->where([
            'store_id' => $store, 'environment' => config('platform_runtime.environment'), 'actor_kind' => $kind,
        ])->whereIn('actor_id', $ids)->whereNull('revoked_at')->get();
        foreach ($devices as $device) {
            $this->device($device, $title, $body, $data);
        }

        return $devices->count();
    }

    public function token(string $token, string $title, string $body, array $data): string
    {
        try {
            return $this->queueToken($token, $title, $body, $data);
        } catch (\Throwable $error) {
            if (! $error instanceof OperationFailed || $error->getMessage() !== 'push_registration_required') {
                app(NotificationRunGuard::class)->failed();
            }
            throw $error;
        }
    }

    private function queueToken(string $token, string $title, string $body, array $data): string
    {
        $device = DB::connection('platform')->table('platform_push_devices')->where([
            'store_id' => app(TenantContext::class)->store()->id, 'environment' => config('platform_runtime.environment'),
            'token_hash' => hash('sha256', $token),
        ])->whereNull('revoked_at')->first();
        if (! $device) {
            throw new OperationFailed('push_registration_required');
        }

        return $this->device($device, $title, $body, $data);
    }

    private function device(object $device, string $title, string $body, array $data): string
    {
        if (config('platform.mode') !== 'platform' || ! config('platform_runtime.enabled') || ! Schema::hasTable('employee_push_outbox')) {
            throw new OperationFailed('business_push_outbox_unavailable');
        }
        $id = (string) Str::uuid();
        $payload = app(PushRegistry::class)->payload($device, $title, $body, $data);
        DB::table('employee_push_outbox')->insert(['id' => $id, 'store_id' => app(TenantContext::class)->store()->id,
            'environment' => config('platform_runtime.environment'), 'encrypted_payload' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
            'expires_at' => now()->addDay(), 'dispatched_at' => null, 'created_at' => now()]);

        return $id;
    }

    public function dispatch(Store $store, bool $enqueue = true): int
    {
        return app(StoreOperationLock::class)->run($store->id, fn () => app(RuntimeScope::class)->run($store, function () use ($store, $enqueue) {
            app(EmployeeAccountWorkspace::class)->applyPending();
            if (! Schema::hasTable('employee_push_outbox')) {
                return 0;
            }
            $pending = DB::table('employee_push_outbox')->where(['store_id' => $store->id, 'environment' => config('platform_runtime.environment')])
                ->whereNull('dispatched_at')->orderBy('created_at')->orderBy('id')->limit(100)->get();
            $count = 0;
            foreach ($pending as $row) {
                if (now()->greaterThanOrEqualTo($row->expires_at)) {
                    DB::table('employee_push_outbox')->where('id', $row->id)->update(['dispatched_at' => now()]);

                    continue;
                }
                $payload = json_decode(Crypt::decryptString($row->encrypted_payload), true, flags: JSON_THROW_ON_ERROR);
                $runs = app(TaskRuns::class);
                $run = $runs->create($store->id, 'runtime.push', 'business-outbox:'.$row->id, $payload);
                if ($enqueue && $run->status === 'queued' && $run->dispatched_at === null) {
                    $runs->enqueue($run);
                }
                DB::table('employee_push_outbox')->where('id', $row->id)->update(['dispatched_at' => now()]);
                $count++;
            }

            return $count;
        }));
    }
}
