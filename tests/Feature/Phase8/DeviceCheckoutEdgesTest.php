<?php

namespace Tests\Feature\Phase8;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RetailStaging\UiFixtureFailure;
use Tests\Support\Phase8MemoryTestCase;

use function RetailStaging\checkoutEdgeApply;
use function RetailStaging\checkoutEdgeMatches;
use function RetailStaging\checkoutEdgeState;

class DeviceCheckoutEdgesTest extends Phase8MemoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('deployment/retail-staging/device_engagement_fixtures.php');
        require_once base_path('deployment/retail-staging/device_checkout_edges.php');
        $db = DB::connection('platform');
        $db->statement('CREATE TABLE products(id INTEGER PRIMARY KEY,normailPrice REAL,stock INTEGER)');
        $db->statement('CREATE TABLE online_store_listings(id INTEGER PRIMARY KEY,status TEXT)');
        $db->statement('CREATE TABLE online_store_settings(id INTEGER PRIMARY KEY,maintenance_mode INTEGER)');
        $db->table('products')->insert([['id' => 1, 'normailPrice' => 100, 'stock' => 250], ['id' => 2, 'normailPrice' => 120, 'stock' => 300]]);
        $db->table('online_store_listings')->insert(['id' => 1, 'status' => 'published']);
        $db->table('online_store_settings')->insert(['id' => 1, 'maintenance_mode' => 0]);
    }

    public function test_each_edge_is_temporary_restorable_and_leaves_other_products_unchanged(): void
    {
        $db = DB::connection('platform');
        $before = checkoutEdgeState($db);
        $other = $db->table('products')->where('id', 2)->first();
        foreach (['price', 'stock', 'hidden', 'maintenance'] as $case) {
            $after = checkoutEdgeApply($db, $before, $case);
            $this->assertFalse(checkoutEdgeMatches($before, $after));
            $this->assertEquals($other, $db->table('products')->where('id', 2)->first());
            $this->assertTrue(checkoutEdgeMatches($before, checkoutEdgeApply($db, $before, 'restore')));
        }
    }

    public function test_unknown_edits_are_not_overwritten_by_restore(): void
    {
        $db = DB::connection('platform');
        $before = checkoutEdgeState($db);
        $db->table('products')->where('id', 1)->update(['stock' => 249]);
        $this->expectException(UiFixtureFailure::class);
        $this->expectExceptionMessage('edge_state_changed');
        try {
            checkoutEdgeApply($db, $before, 'restore');
        } finally {
            $this->assertSame(249, (int) $db->table('products')->where('id', 1)->value('stock'));
        }
    }

    public function test_write_failure_rolls_back_product_listing_and_settings(): void
    {
        $db = DB::connection('platform');
        $before = checkoutEdgeState($db);
        $db->unprepared("CREATE TRIGGER deny_edge BEFORE UPDATE ON online_store_listings BEGIN SELECT RAISE(ABORT, 'Synthetic failure'); END");
        try {
            checkoutEdgeApply($db, $before, 'price');
            $this->fail('Forced write failure must propagate.');
        } catch (QueryException) {
            $this->assertTrue(checkoutEdgeMatches($before, checkoutEdgeState($db)));
        }
    }
}
