<?php

namespace Tests\Feature\Phase4;

use App\Jobs\RunTenantOperation;
use App\Models\Platform\Organization;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\StoreBranding;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\TenantDatabaseResource;
use App\Models\Platform\TenantOperationRun;
use App\Models\Platform\TenantSchemaVersion;
use App\Tenancy\Operations\BackupCipher;
use App\Tenancy\Operations\MysqlSnapshot;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\TenantBackup;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\Operations\TenantOperations;
use App\Tenancy\StoreTokenIssuer;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;
use PDO;
use RuntimeException;
use Tests\TestCase;

class TenantOperationsTest extends TestCase
{
    private string $root;

    private bool $mysql = false;

    private array $profiles = [];

    private Store $store;

    private PlatformUser $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config()->set('platform.mode', 'platform');
        $profileFile = getenv('PHASE4_MYSQL_CONFIG');
        if ($profileFile) {
            $this->profiles = json_decode(file_get_contents($profileFile), true, flags: JSON_THROW_ON_ERROR);
            $profile = $this->profiles['central'];
            $infra = $this->profiles['infra'];
            if (! preg_match('/^retail_platform_phase4_test_central_[a-z0-9_]+$/D', $profile['database'] ?? '')
                || ($profile['driver'] ?? null) !== 'mysql' || ($profile['host'] ?? '') !== '127.0.0.1'
                || ($infra['host'] ?? '') !== '127.0.0.1' || (int) $infra['port'] !== (int) $profile['port']
                || in_array($profile['username'] ?? '', ['', 'root'], true)
                || in_array($infra['username'] ?? '', ['', 'root'], true)) {
                throw new RuntimeException('Explicit isolated central and limited infrastructure accounts required.');
            }
            $this->mysql = true;
        }
        config()->set('database.connections.platform', $this->mysql ? $this->profiles['central'] :
            ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        DB::purge('platform');
        $this->assertSame(0, Artisan::call('platform:migrate', ['--force' => true]));
        $this->resetCentralFixtures();
        $this->root = base_path('.phase4/test-'.Str::uuid());
        mkdir($this->root, 0700, true);
        config()->set('tenant_operations.enabled', true);
        config()->set('tenant_operations.files_root', $this->root.'/files');
        config()->set('tenant_operations.backup_root', $this->root.'/backups');
        config()->set('tenant_operations.backup_key', base64_encode(random_bytes(32)));
        foreach ($this->profiles['infra'] ?? ['host' => '', 'username' => ''] as $key => $value) {
            config()->set('tenant_operations.'.$key, $value);
        }
        if (PHP_OS_FAMILY === 'Windows') {
            config()->set('tenant_operations.mysql_binary', 'C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysql.exe');
            config()->set('tenant_operations.dump_binary', 'C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysqldump.exe');
        }
        $organization = Organization::create(['name' => 'Disposable organization', 'status' => 'active']);
        $this->owner = PlatformUser::create(['name' => 'Disposable owner', 'email' => 'owner@example.test',
            'password' => 'disposable-password', 'status' => 'active', 'is_super_admin' => false]);
        $this->store = $this->createStore($organization, 'first');
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            $resolved = str_replace('\\', '/', realpath($this->root));
            $parent = str_replace('\\', '/', realpath(base_path('.phase4'))).'/test-';
            if (! str_starts_with($resolved, $parent)) {
                throw new RuntimeException('Unsafe test fixture cleanup.');
            }
            File::deleteDirectory($resolved);
        }
        parent::tearDown();
    }

    private function resetCentralFixtures(): void
    {
        $connection = DB::connection('platform');
        // This method is reachable only after the exact disposable schema gate.
        $connection->table('platform_personal_access_tokens')->delete();
        foreach (['support_access_sessions', 'store_invitations', 'platform_sessions', 'organization_memberships'] as $table) {
            $connection->table($table)->delete();
        }
        foreach (['platform_failed_jobs', 'platform_jobs', 'tenant_schema_versions', 'store_brandings',
            'tenant_database_resources'] as $table) {
            $connection->table($table)->delete();
        }
        $connection->table('tenant_operation_runs')->where('kind', 'restore')->delete();
        foreach (['tenant_operation_runs', 'platform_personal_access_tokens', 'store_memberships',
            'subscription_events', 'subscriptions', 'plan_features', 'platform_audit_logs', 'stores',
            'organizations', 'plans', 'platform_users'] as $table) {
            $connection->table($table)->delete();
        }
    }

    private function createStore(Organization $organization, string $slug): Store
    {
        $store = Store::create(['organization_id' => $organization->id, 'name' => 'Store '.$slug, 'slug' => $slug,
            'business_type' => 'retail', 'timezone' => 'Asia/Hebron', 'currency' => 'ILS']);
        $plan = Plan::firstOrCreate(['code' => 'test'], ['name' => 'Test', 'price_minor' => 0,
            'currency' => 'ILS', 'billing_interval' => 'month', 'is_active' => true]);
        $store->subscriptions()->create(['plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addYear()->toDateString()]);

        return $store;
    }

    private function rejected(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Unsafe action succeeded: '.$message);
        } catch (OperationFailed $error) {
            $this->assertSame($message, $error->getMessage());
        }
    }

    private function assertClean(): void
    {
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('web', Auth::getDefaultDriver());
        $this->assertSame([], array_filter(array_keys(config('database.connections')), fn ($key) => str_starts_with($key, 'tenant_')));
        $this->assertSame([], array_filter(array_keys(DB::getConnections()), fn ($key) => str_starts_with($key, 'tenant_')));
    }

    public function test_operations_are_disabled_without_explicit_configuration(): void
    {
        config()->set('tenant_operations.enabled', false);
        $this->rejected(fn () => app(TenantOperations::class)->request('provision', $this->store->id, 'one', $this->owner->id), 'tenant_operations_disabled');
        $this->assertSame(0, TenantOperationRun::count());
        $this->assertClean();
    }

    public function test_idempotency_conflicts_and_pending_operation_are_checked_centrally(): void
    {
        $operations = app(TenantOperations::class);
        $run = $operations->request('provision', $this->store->id, 'same', $this->owner->id);
        $again = $operations->request('provision', $this->store->id, 'same', $this->owner->id);
        $this->assertSame($run->id, $again->id);
        $this->rejected(fn () => $operations->request('provision', $this->store->id, 'same'), 'idempotency_payload_mismatch');
        $this->rejected(fn () => $operations->request('provision', $this->store->id, 'different', $this->owner->id), 'resume_existing_operation_first');
        $this->assertSame(1, TenantOperationRun::count());
        $this->assertSame(1, PlatformAuditLog::where('action', 'tenant.provision_requested')->count());
    }

    public function test_invalid_owners_and_legacy_database_registration_cannot_be_provisioned(): void
    {
        $operations = app(TenantOperations::class);
        $this->owner->update(['is_super_admin' => true]);
        $this->rejected(fn () => $operations->request('provision', $this->store->id, 'one', $this->owner->id), 'store_not_eligible_for_provisioning');
        $this->owner->update(['is_super_admin' => false]);
        $this->store->forceFill(['database_name' => 'doctor_bike'])->save();
        $this->rejected(fn () => $operations->request('provision', $this->store->id, 'one', $this->owner->id), 'store_not_eligible_for_provisioning');
        $this->rejected(fn () => $operations->request('drop', $this->store->id, 'one'), 'invalid_operation_request');
        $this->assertSame(0, TenantDatabaseResource::count());
        $this->assertClean();
    }

    public function test_queue_payload_has_explicit_identifiers_and_no_credentials(): void
    {
        $operations = app(TenantOperations::class);
        $run = $operations->request('provision', $this->store->id, 'one', $this->owner->id);
        $operations->enqueue($run);
        $row = DB::connection('platform')->table('platform_jobs')->sole();
        $this->assertStringContainsString($this->store->id, $row->payload);
        $this->assertStringContainsString($run->id, $row->payload);
        $this->assertStringNotContainsString('disposable-password', $row->payload);
        $this->assertStringNotContainsString(config('tenant_operations.backup_key'), $row->payload);
        $this->assertSame('tenant-operations', $row->queue);
        $this->assertSame(0, config('database.connections.mysql.database') === config('database.connections.platform.database') ? 1 : 0);
    }

    public function test_storage_paths_are_scoped_and_traversal_is_rejected(): void
    {
        $files = app(TenantFiles::class);
        $a = $files->namespace($this->store->id);
        $b = $files->namespace((string) Str::uuid());
        $this->assertNotSame($a, $b);
        $this->assertStringContainsString('/tenants/'.$this->store->id, $a);
        foreach (['../foreign', '/absolute', 'a//b', 'a/../b', 'C:/private', 'a\\b', "null\0byte"] as $path) {
            $this->rejected(fn () => $files->within($a, $path), 'invalid_relative_path');
        }
        $this->expectException(LogicException::class);
        $files->path('private.txt');
    }

    public function test_private_roots_and_workspace_cleanup_cannot_target_public_or_parent_paths(): void
    {
        $files = app(TenantFiles::class);
        config()->set('tenant_operations.files_root', public_path());
        $this->rejected(fn () => $files->namespace($this->store->id), 'public_storage_forbidden');
        $this->rejected(fn () => $files->cleanup(base_path()), 'unsafe_workspace_cleanup');
    }

    public function test_streaming_backup_encryption_authenticates_chunks_and_final_tag(): void
    {
        $cipher = app(BackupCipher::class);
        $plain = str_repeat('private-fixture-', 160000);
        file_put_contents($this->root.'/plain', $plain);
        $cipher->encrypt($this->root.'/plain', $this->root.'/encrypted');
        $cipher->decrypt($this->root.'/encrypted', $this->root.'/restored');
        $this->assertSame(hash('sha256', $plain), hash_file('sha256', $this->root.'/restored'));
        $encrypted = file_get_contents($this->root.'/encrypted');
        $this->assertStringNotContainsString('private-fixture-', $encrypted);
        $encrypted[100] = chr(ord($encrypted[100]) ^ 1);
        file_put_contents($this->root.'/tampered', $encrypted);
        $this->rejected(fn () => $cipher->decrypt($this->root.'/tampered', $this->root.'/bad'), 'backup_authentication_failed');
        file_put_contents($this->root.'/truncated', substr(file_get_contents($this->root.'/encrypted'), 0, -3));
        $this->rejected(fn () => $cipher->decrypt($this->root.'/truncated', $this->root.'/short'), 'backup_authentication_failed');
    }

    public function test_missing_and_wrong_backup_keys_fail_closed(): void
    {
        $cipher = app(BackupCipher::class);
        config()->set('tenant_operations.backup_key', '');
        $this->rejected(fn () => $cipher->key(), 'independent_backup_key_required');
        config()->set('tenant_operations.backup_key', base64_encode(random_bytes(32)));
        file_put_contents($this->root.'/plain', 'secret');
        $cipher->encrypt($this->root.'/plain', $this->root.'/encrypted');
        config()->set('tenant_operations.backup_key', base64_encode(random_bytes(32)));
        $this->rejected(fn () => $cipher->decrypt($this->root.'/encrypted', $this->root.'/wrong'), 'backup_authentication_failed');
    }

    public function test_legacy_scheduler_is_closed_in_platform_mode(): void
    {
        $this->assertSame([], app(Kernel::class)->resolveConsoleSchedule()->events());
    }

    public function test_command_requires_intent_and_exposes_only_status_metadata(): void
    {
        $this->artisan('platform:tenant', ['action' => 'provision', 'store' => $this->store->id,
            '--owner' => $this->owner->id, '--key' => 'cli'])->assertFailed();
        $this->assertSame(0, TenantOperationRun::count());
        $this->artisan('platform:tenant', ['action' => 'provision', 'store' => $this->store->id,
            '--owner' => $this->owner->id, '--key' => 'cli', '--force' => true])->assertSuccessful();
        $this->assertSame(1, TenantOperationRun::count());
        $this->assertSame(1, DB::connection('platform')->table('platform_jobs')->count());
    }

    public function test_cross_store_restore_reference_is_rejected_before_allocation(): void
    {
        $foreign = $this->createStore($this->store->organization, 'foreign');
        $backup = TenantOperationRun::create(['store_id' => $foreign->id, 'kind' => 'backup', 'idempotency_key' => 'foreign', 'status' => 'succeeded']);
        $this->rejected(fn () => app(TenantOperations::class)->request('restore', $this->store->id, 'restore', null, $backup->id), 'invalid_store_backup');
        $this->assertSame(0, TenantDatabaseResource::count());
    }

    public function test_exhausted_queued_job_records_a_safe_failure_without_overwriting_success(): void
    {
        $run = app(TenantOperations::class)->request('provision', $this->store->id, 'job-failure', $this->owner->id);
        $job = new RunTenantOperation($this->store->id, $run->id);
        $job->failed(new RuntimeException('password=must-not-leak'));
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame('queue_retries_exhausted', $run->fresh()->error_code);
        $run->update(['status' => 'succeeded']);
        $job->failed(new RuntimeException('second failure'));
        $this->assertSame('succeeded', $run->fresh()->status);
        $this->assertStringNotContainsString('must-not-leak', $run->fresh()->toJson());
    }

    public function test_a_job_cannot_substitute_another_store_identifier(): void
    {
        $run = app(TenantOperations::class)->request('provision', $this->store->id, 'job-store', $this->owner->id);
        try {
            (new RunTenantOperation((string) Str::uuid(), $run->id))->handle(app(TenantOperations::class));
            $this->fail('Cross-store operation executed.');
        } catch (ModelNotFoundException $error) {
            $this->assertSame('queued', $run->fresh()->status);
        }
        $this->assertSame(0, TenantDatabaseResource::count());
        $this->assertClean();
    }

    public function test_migration_rejects_an_unmanaged_database_before_tenant_connection(): void
    {
        $this->store->forceFill(['status' => 'active', 'database_name' => 'doctor_bike'])->save();
        $run = app(TenantOperations::class)->request('migrate', $this->store->id, 'no-adoption');
        $this->rejected(fn () => app(TenantOperations::class)->execute($this->store->id, $run->id), 'managed_database_resource_required');
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame('maintenance', $this->store->fresh()->status);
        $this->assertClean();
    }

    public function test_full_mysql_provision_retry_queue_isolation_backup_restore_and_retention(): void
    {
        if (! $this->mysql) {
            $this->markTestSkipped('Explicit disposable MySQL profiles required for full source migrations.');
        }
        $operations = app(TenantOperations::class);
        $a = $this->store;
        $b = $this->createStore($a->organization, 'second');
        $run = $operations->request('provision', $a->id, 'first', $this->owner->id);
        $failed = false;
        Event::listen('tenant.operation.step', function ($runId, $step) use ($run, &$failed): void {
            if ($runId === $run->id && $step === 'owner_projection' && ! $failed) {
                $failed = true;
                throw new RuntimeException('password=should-never-be-recorded');
            }
        });
        $this->rejected(fn () => $operations->execute($a->id, $run->id), 'RuntimeException');
        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertSame('owner_projection', $run->step);
        $this->assertSame('provisioning', $a->fresh()->status);
        $this->assertStringNotContainsString('should-never-be-recorded', PlatformAuditLog::all()->toJson());
        $database = $a->fresh()->database_name;
        $this->assertClean();
        $operations->enqueue($run);
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'platform', '--queue' => 'tenant-operations', '--once' => true, '--tries' => 3, '--timeout' => 1800]));
        $this->assertSame(0, DB::connection('platform')->table('platform_jobs')->count(), Artisan::output());
        $this->assertSame('succeeded', $run->fresh()->status, Artisan::output());
        $this->assertSame(2, $run->fresh()->attempts);
        $this->assertSame($database, $a->fresh()->database_name);
        $operations->execute($a->id, $run->id);
        $this->assertSame(2, $run->fresh()->attempts);
        $other = $operations->request('provision', $b->id, 'second', $this->owner->id);
        (new RunTenantOperation($b->id, $other->id))->handle($operations);
        $a->refresh();
        $b->refresh();
        $this->assertNotSame($a->database_name, $b->database_name);
        $this->assertSame(2, StoreBranding::count());
        $this->assertSame(2, TenantDatabaseResource::count());
        $this->assertSame(2, StoreMembership::count());
        $this->assertSame(439, TenantSchemaVersion::where('store_id', $a->id)->sole()->migration_count);
        foreach ([$a, $b] as $store) {
            app(TenantExecution::class)->run($store, function ($connection) use ($store): void {
                $this->assertCount(291, $connection->getSchemaBuilder()->getTableListing(null, false));
                $this->assertSame(1, $connection->table('users')->count());
                $this->assertSame(0, $connection->table('products')->count());
                $this->assertSame(0, $connection->table('sales_orders')->count());
                $this->assertSame(0, $connection->table('online_store_settings')->value('store_enabled'));
                $connection->table('app_settings')->insert(['key' => 'isolation_marker', 'value' => $store->slug]);
            });
        }
        $membership = StoreMembership::where('store_id', $a->id)->sole();
        $token = app(StoreTokenIssuer::class)->issue($this->owner, $membership);
        $this->withToken($token)->postJson('/api/me')->assertOk()->assertJsonPath('user.email', $this->owner->email);
        $this->withToken($token)->getJson('/api/app/settings')->assertOk()->assertJsonPath('status', 'success');
        $this->assertClean();
        $aProfile = $a->connection_config;
        $pdo = new PDO('mysql:host='.$aProfile['host'].';port='.$aProfile['port'].';dbname='.$aProfile['database'],
            $aProfile['username'], $aProfile['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        try {
            $pdo->query('SELECT * FROM `'.$b->database_name.'`.users');
            $this->fail('A database user accessed B.');
        } catch (\PDOException $error) {
            $this->assertContains($error->errorInfo[1], [1044, 1142]);
        }
        $lockKey = 'retail-store:'.$a->id;
        $centralProfile = $this->profiles['central'];
        $independent = new PDO('mysql:host='.$centralProfile['host'].';port='.$centralProfile['port'].';dbname='.$centralProfile['database'],
            $centralProfile['username'], $centralProfile['password']);
        $lock = $independent->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockKey]);
        $this->assertSame(1, (int) $lock->fetchColumn());
        $this->withToken($token)->postJson('/api/me')->assertStatus(409)->assertJsonPath('code', 'tenant_operation_busy');
        $independent->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockKey]);
        $files = app(TenantFiles::class);
        file_put_contents($files->namespace($a->id).'/fixture-image.bin', "A-private-\0image");
        file_put_contents($files->namespace($b->id).'/fixture-image.bin', 'B-private-image');
        $upgrade = $operations->request('migrate', $a->id, 'upgrade');
        $interruptedUpgrade = false;
        Event::listen('tenant.operation.step', function ($runId, $step) use ($upgrade, &$interruptedUpgrade): void {
            if ($runId === $upgrade->id && $step === 'smoke' && ! $interruptedUpgrade) {
                $interruptedUpgrade = true;
                throw new OperationFailed('injected_migration_interrupt');
            }
        });
        $this->rejected(fn () => $operations->execute($a->id, $upgrade->id), 'injected_migration_interrupt');
        $this->assertSame('maintenance', $a->fresh()->status);
        $this->withToken($token)->postJson('/api/me')->assertForbidden();
        $this->assertClean();
        $operations->execute($a->id, $upgrade->id);
        $this->assertSame('succeeded', $upgrade->fresh()->status);
        $this->assertSame(2, $upgrade->fresh()->attempts);
        $backup = $operations->request('backup', $a->id, 'backup');
        $operations->execute($a->id, $backup->id);
        $backup->refresh();
        $this->assertSame('succeeded', $backup->status);
        $artifact = app(TenantBackup::class)->artifact($backup);
        $this->assertSame(hash_file('sha256', $artifact), $backup->artifact_sha256);
        $this->assertStringNotContainsString('A-private-', file_get_contents($artifact));
        app(TenantExecution::class)->run($a, fn ($connection) => $connection->table('app_settings')->where('key', 'isolation_marker')->update(['value' => 'changed-after-backup']));
        file_put_contents($files->namespace($a->id).'/fixture-image.bin', 'changed-after-backup');
        $restore = $operations->request('restore', $a->id, 'restore', null, $backup->id);
        $this->app->instance(MysqlSnapshot::class, new class extends MysqlSnapshot
        {
            private bool $interrupt = true;

            public function restore(array $profile, string $workspace): void
            {
                parent::restore($profile, $workspace);
                if ($this->interrupt) {
                    $this->interrupt = false;
                    throw new OperationFailed('injected_restore_interrupt');
                }
            }
        });
        $this->rejected(fn () => $operations->execute($a->id, $restore->id), 'injected_restore_interrupt');
        $this->assertSame('active', $a->fresh()->status);
        $this->assertSame($database, $a->fresh()->database_name);
        $this->assertNull($backup->fresh()->restored_at);
        $restoreResourceId = TenantDatabaseResource::where('operation_id', $restore->id)->sole()->id;
        $this->assertClean();
        $operations->execute($a->id, $restore->id);
        $this->assertTrue($restore->fresh()->details['verified']);
        $this->assertSame(2, $restore->fresh()->attempts);
        $this->assertSame($restoreResourceId, TenantDatabaseResource::where('operation_id', $restore->id)->sole()->id);
        $this->assertNotNull($backup->fresh()->restored_at);
        $this->assertSame($database, $a->fresh()->database_name);
        $this->assertSame('active', $a->fresh()->status);
        $restoredResource = TenantDatabaseResource::where('operation_id', $restore->id)->sole();
        $sandbox = clone $a;
        $sandbox->forceFill(['database_name' => $restoredResource->database_name, 'connection_config' => $restoredResource->connection_config]);
        $this->assertNotSame($database, $restoredResource->database_name);
        app(TenantExecution::class)->run($sandbox, function ($connection): void {
            $this->assertSame('first', $connection->table('app_settings')->where('key', 'isolation_marker')->value('value'));
        });
        $this->assertSame("A-private-\0image", file_get_contents($files->root('backup_root').'/restore-sandboxes/'.$restore->id.'/files/fixture-image.bin'));
        $this->assertSame('changed-after-backup', file_get_contents($files->namespace($a->id).'/fixture-image.bin'));
        $this->assertSame('B-private-image', file_get_contents($files->namespace($b->id).'/fixture-image.bin'));
        app(TenantExecution::class)->run($a, fn ($connection) => $this->assertSame('changed-after-backup', $connection->table('app_settings')->where('key', 'isolation_marker')->value('value')));
        app(TenantExecution::class)->run($b, fn ($connection) => $this->assertSame('second', $connection->table('app_settings')->where('key', 'isolation_marker')->value('value')));
        $secondBackup = $operations->request('backup', $a->id, 'second-backup');
        $operations->execute($a->id, $secondBackup->id);
        $backup->update(['expires_at' => now()->subDay(), 'created_at' => now()->subDays(2)]);
        $secondBackup->update(['expires_at' => now()->subDay()]);
        $this->assertSame(1, app(StoreOperationLock::class)->run($a->id, fn () => app(TenantBackup::class)->prune($a->id)));
        $this->assertFileDoesNotExist($artifact);
        $this->assertNotNull($backup->fresh()->pruned_at);
        $this->assertFileExists(app(TenantBackup::class)->artifact($secondBackup));
        $this->assertGreaterThan(0, PlatformAuditLog::where('action', 'tenant.restore_succeeded')->count());
        $this->assertClean();
    }
}
