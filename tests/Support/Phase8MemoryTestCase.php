<?php

namespace Tests\Support;

use App\Models\Platform\Organization;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\Subscription;
use App\Tenancy\GuardedDatabaseManager;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/** Central RAM fixture; subclasses explicitly opt into synthetic tenant RAM. No DB files. */
abstract class Phase8MemoryTestCase extends TestCase
{
    protected array $stores = [];

    protected array $memberships = [];

    protected array $tokens = [];

    protected array $queries = [];

    protected PlatformUser $owner;

    protected function setUp(): void
    {
        if (getenv('RETAIL_PHASE8_MEMORY_TESTS') !== '1') {
            $this->markTestSkipped('Use the explicit phpunit.phase8-memory.xml configuration after authorizing RAM-only DB tests.');
        }
        parent::setUp();
        if (config('platform.mode') !== 'platform'
            || ! DB::getFacadeRoot() instanceof GuardedDatabaseManager
            || config('database.connections.platform.driver') !== 'sqlite'
            || config('database.connections.platform.database') !== ':memory:') {
            throw new LogicException('Phase 8 requires guarded platform mode and SQLite :memory: only.');
        }
        $central = DB::connection('platform');
        $central->beforeExecuting(function ($query, $bindings, $connection): void {
            if ($connection->getName() !== 'platform' || $connection->getDriverName() !== 'sqlite'
                || $connection->getDatabaseName() !== ':memory:') {
                throw new LogicException('Only the central SQLite RAM connection is permitted.');
            }
        });
        DB::listen(function (QueryExecuted $query): void {
            $this->queries[] = ['connection' => $query->connectionName, 'sql' => $query->sql];
        });
        $this->assertSame(0, Artisan::call('platform:migrate', ['--force' => true]));
        $organization = Organization::create(['name' => 'RAM-only organization', 'status' => 'active']);
        $this->owner = PlatformUser::create(['name' => 'RAM-only owner', 'email' => 'owner@example.test',
            'password' => 'disposable-password', 'status' => 'active', 'is_super_admin' => false]);
        $plan = Plan::create(['name' => 'RAM-only plan', 'code' => 'memory-test', 'price_minor' => 0,
            'currency' => 'ILS', 'billing_interval' => 'month', 'is_active' => true]);
        foreach (['a', 'b'] as $key) {
            $store = new Store(['organization_id' => $organization->id, 'name' => 'Store '.$key,
                'slug' => 'store-'.$key, 'business_type' => 'retail', 'timezone' => 'Asia/Hebron', 'currency' => 'ILS']);
            // Deliberately no usable operational connection or local users DB.
            $store->forceFill(['status' => 'active', 'database_name' => null, 'connection_config' => null])->save();
            Subscription::create(['store_id' => $store->id, 'plan_id' => $plan->id, 'status' => 'active',
                'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addDay()->toDateString()]);
            $member = StoreMembership::create(['platform_user_id' => $this->owner->id, 'store_id' => $store->id,
                'tenant_user_id' => 1, 'role' => 'owner', 'status' => 'active']);
            $this->stores[$key] = $store;
            $this->memberships[$key] = $member;
            $this->tokens[$key] = app(StoreTokenIssuer::class)->issue($this->owner, $member);
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->app) {
                foreach ($this->queries as $query) {
                    $this->assertContains($query['connection'], $this->allowedRamConnections(), 'All SQL must remain on the explicitly permitted RAM connections.');
                }
                $this->assertSame([], array_values(array_diff(array_keys(DB::getConnections()), $this->allowedRamConnections())));
            }
        } finally {
            parent::tearDown();
        }
    }

    protected function allowedRamConnections(): array
    {
        return ['platform'];
    }
}
