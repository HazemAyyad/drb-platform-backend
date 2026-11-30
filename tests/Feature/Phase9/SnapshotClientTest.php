<?php

namespace Tests\Feature\Phase9;

use App\Tenancy\Operations\MysqlSnapshot;
use App\Tenancy\Operations\OperationFailed;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\Phase8MemoryTestCase;

class SnapshotClientTest extends Phase8MemoryTestCase
{
    public function test_mysql_and_mariadb_dump_clients_keep_vendor_flags_and_secrets_separate(): void
    {
        foreach (['mysql', 'mariadb'] as $flavor) {
            $workspace = 'F:/retail-platform-build-cache/backup-artifact-tests/'.Str::uuid();
            File::ensureDirectoryExists($workspace);
            config()->set('tenant_operations.dump_flavor', $flavor);
            config()->set('tenant_operations.dump_binary', 'not-executed-'.$flavor);
            $process = \Mockery::mock(Process::class);
            $process->shouldReceive('setTimeout')->once()->andReturnSelf();
            $process->shouldReceive('disableOutput')->once()->andReturnSelf();
            $process->shouldReceive('run')->once()->andReturnUsing(function () use ($workspace) {
                file_put_contents($workspace.'/database.sql', 'Synthetic dump bytes; never imported.');

                return 0;
            });
            $snapshot = new class($process) extends MysqlSnapshot
            {
                public array $arguments = [];

                public function __construct(private Process $fixtureProcess) {}

                protected function process(array $arguments): Process
                {
                    $this->arguments = $arguments;

                    return $this->fixtureProcess;
                }
            };
            $path = $snapshot->export(['host' => '127.0.0.1', 'port' => 3306, 'database' => 'synthetic_only',
                'username' => 'synthetic_user', 'password' => 'synthetic-secret-never-in-argv'], $workspace);
            $this->assertSame('Synthetic dump bytes; never imported.', file_get_contents($path));
            $this->assertSame($flavor === 'mysql', in_array('--set-gtid-purged=OFF', $snapshot->arguments, true));
            $this->assertSame($flavor === 'mysql', in_array('--column-statistics=0', $snapshot->arguments, true));
            $this->assertContains('--single-transaction', $snapshot->arguments);
            $this->assertContains('--skip-lock-tables', $snapshot->arguments);
            $this->assertContains('--ignore-table=synthetic_only._retail_platform_identity', $snapshot->arguments);
            $this->assertStringNotContainsString('synthetic-secret', implode(' ', $snapshot->arguments));
            $this->assertStringContainsString('synthetic-secret-never-in-argv', file_get_contents($workspace.'/client.cnf'));
        }
    }

    public function test_unknown_client_flavor_is_rejected_before_any_process_or_database_access(): void
    {
        config()->set('tenant_operations.dump_flavor', 'unknown');
        $this->expectException(OperationFailed::class);
        $this->expectExceptionMessage('unsupported_snapshot_client');
        app(MysqlSnapshot::class)->export([], 'unused');
    }
}
