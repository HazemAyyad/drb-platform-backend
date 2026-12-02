<?php

namespace Tests\Feature\Phase9;

use App\Tenancy\GuardedDatabaseManager;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Mockery;
use PDOException;
use Tests\Support\Phase8MemoryTestCase;

class TenantConnectionRetryTest extends Phase8MemoryTestCase
{
    private function attempt(int $code, int $attempts, bool $recover = false): void
    {
        $original = DB::getFacadeRoot();
        $context = app(TenantContext::class);
        $store = $this->stores['a'];
        $store->forceFill(['database_name' => 'synthetic', 'connection_config' => ['driver' => 'mysql', 'host' => 'synthetic.invalid',
            'port' => 3306, 'database' => 'synthetic', 'username' => 'synthetic', 'password' => 'synthetic']]);
        $context->activateOperation($store);
        $name = $context->connectionName();
        $failure = new PDOException('Synthetic connection failure');
        $failure->errorInfo = ['HY000', $code, 'Synthetic connection failure'];
        $connection = Mockery::mock(Connection::class);
        $ram = $original->connection('platform')->getPdo();
        $calls = 0;
        $connection->shouldReceive('getPdo')->times($attempts)->andReturnUsing(function () use (&$calls, $attempts, $recover, $failure, $ram) {
            if (++$calls < $attempts || ! $recover) {
                throw $failure;
            }

            return $ram;
        });
        $manager = Mockery::mock(GuardedDatabaseManager::class);
        $manager->shouldReceive('purge')->with($name)->times($attempts);
        $manager->shouldReceive('setDefaultConnection')->with($name)->once();
        $manager->shouldReceive('connection')->with($name)->times($attempts)->andReturn($connection);
        DB::swap($manager);
        try {
            app(TenantConnectionManager::class)->connect($context);
            $this->assertTrue($recover, 'An exhausted connection must stay closed.');
        } catch (TenantAccessDenied $error) {
            $this->assertSame(503, $error->getResponse()->getStatusCode());
            $this->assertSame('tenant_database_unavailable', $error->getResponse()->getData(true)['code']);
        } finally {
            DB::swap($original);
            $context->clear();
        }
    }

    public function test_transient_connect_failure_is_bounded_before_any_statement_runs(): void
    {
        $this->attempt(2002, 3);
    }

    public function test_rejected_credentials_are_not_retried(): void
    {
        $this->attempt(1045, 1);
    }

    public function test_a_recovered_connection_continues_without_executing_a_business_statement(): void
    {
        $this->attempt(2002, 2, true);
    }
}
