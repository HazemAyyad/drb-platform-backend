<?php

namespace Tests\Feature\Phase9;

use App\Tenancy\GuardedDatabaseManager;
use App\Tenancy\PlatformConnectionWarmup;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Support\Phase8MemoryTestCase;

class PlatformConnectionWarmupTest extends Phase8MemoryTestCase
{
    private function attempt(int $code, int $attempts, bool $recover = false, int $transaction = 0): void
    {
        $original = DB::getFacadeRoot();
        $ram = $original->connection('platform')->getPdo();
        $error = new \PDOException('Synthetic connection failure');
        $error->errorInfo = ['HY000', $code, 'Synthetic connection failure'];
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('transactionLevel')->zeroOrMoreTimes()->andReturn($transaction);
        $calls = 0;
        $connection->shouldReceive('getPdo')->times($attempts)->andReturnUsing(function () use (&$calls, $attempts, $recover, $ram, $error) {
            if (++$calls < $attempts || ! $recover) {
                throw $error;
            }

            return $ram;
        });
        $manager = Mockery::mock(GuardedDatabaseManager::class);
        $manager->shouldReceive('connection')->with('platform')->times($attempts)->andReturn($connection);
        $manager->shouldReceive('purge')->with('platform')->times($attempts - 1);
        DB::swap($manager);
        try {
            app(PlatformConnectionWarmup::class)->connect();
            $this->assertTrue($recover);
        } catch (TenantAccessDenied $denied) {
            $this->assertFalse($recover);
            $this->assertSame(503, $denied->getResponse()->getStatusCode());
            $this->assertSame('platform_database_unavailable', $denied->getResponse()->getData(true)['code']);
        } finally {
            DB::swap($original);
        }
    }

    public function test_central_connection_recovers_before_any_authentication_statement(): void
    {
        $this->attempt(2002, 2, true);
    }

    public function test_central_connect_retries_are_bounded(): void
    {
        $this->attempt(2002, 3);
    }

    public function test_rejected_credentials_are_not_retried(): void
    {
        $this->attempt(1045, 1);
    }

    public function test_an_existing_transaction_is_never_purged_or_retried(): void
    {
        $this->attempt(2002, 1, transaction: 1);
    }
}
