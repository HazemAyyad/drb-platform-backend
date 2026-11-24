<?php

namespace Tests\Unit;

use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\StoreOperationLock;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/** SQL-boundary checks only: no Laravel application or PDO/database is opened. */
class StorefrontOperationLockTest extends TestCase
{
    private $originalFacadeApp;

    private object $connection;

    protected function setUp(): void
    {
        $this->originalFacadeApp = Facade::getFacadeApplication();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(new Container);
        $this->connection = new class
        {
            public array $queries = [];

            public bool $available = true;

            public function getDriverName(): string { return 'mysql'; }

            public function selectOne(string $sql, array $bindings): object
            {
                $this->queries[] = [$sql, $bindings];

                return (object) ['acquired' => $this->available ? 1 : 0, 'released' => 1];
            }
        };
        DB::swap(new class($this->connection)
        {
            public function __construct(private object $db) {}

            public function connection(string $name): object
            {
                TestCase::assertSame('platform', $name);

                return $this->db;
            }
        });
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->originalFacadeApp);
    }

    public function test_storefront_can_wait_briefly_and_release_the_same_store_lock(): void
    {
        $release = (new StoreOperationLock)->acquire('11111111-1111-4111-8111-111111111111', 5);
        $release();
        $this->assertSame([
            ['SELECT GET_LOCK(?, ?) AS acquired', ['retail-store:11111111-1111-4111-8111-111111111111', 5]],
            ['SELECT RELEASE_LOCK(?) AS released', ['retail-store:11111111-1111-4111-8111-111111111111']],
        ], $this->connection->queries);
    }

    public function test_infrastructure_operations_still_fail_fast(): void
    {
        $this->connection->available = false;
        try {
            (new StoreOperationLock)->run('11111111-1111-4111-8111-111111111111', fn () => $this->fail('Busy callback ran'));
            $this->fail('Busy lock was accepted');
        } catch (OperationFailed $error) {
            $this->assertSame('store_operation_busy', $error->getMessage());
            $this->assertSame(0, $this->connection->queries[0][1][1]);
        }
    }

    public function test_unbounded_waits_are_rejected_before_database_access(): void
    {
        foreach ([-1, 6] as $wait) {
            try {
                (new StoreOperationLock)->acquire('11111111-1111-4111-8111-111111111111', $wait);
                $this->fail('Invalid wait accepted');
            } catch (OperationFailed) {
                $this->assertSame([], $this->connection->queries);
            }
        }
    }
}
