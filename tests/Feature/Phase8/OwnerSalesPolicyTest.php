<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\StoreTokenIssuer;
use Tests\Support\Phase8CustomerTestCase;

class OwnerSalesPolicyTest extends Phase8CustomerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->anchors as $db) {
            $db->exec("INSERT INTO users(id,name,email,password,type,is_blocked) VALUES(1,'Owner','owner@example.test','unused','admin',0)");
            foreach (['online_store_listings', 'online_store_settings'] as $table) {
                $columns = array_column($db->query('PRAGMA table_info('.$table.')')->fetchAll(\PDO::FETCH_ASSOC), 'name');
                foreach (['updated_at' => 'TEXT', 'updated_by' => 'INTEGER'] as $column => $type) {
                    if (! in_array($column, $columns, true)) {
                        $db->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$type);
                    }
                }
            }
        }
    }

    private function ownerCall(string $method = 'GET', array $body = [], string $shop = 'a', ?string $header = null)
    {
        $this->flushHeaders();

        return $this->json($method, '/api/online-store/sales-policy', $body, [
            'Authorization' => 'Bearer '.$this->tokens[$shop], 'X-Store-ID' => $header ?? $this->stores[$shop]->id,
        ]);
    }

    private function updatePayload(): array
    {
        $listing = $this->ownerCall()->assertOk()->json('data.listings.0');
        $version = $listing['version'];
        unset($listing['version'], $listing['product_name'], $listing['product_code']);

        return ['expected_version' => $version, 'listing' => array_replace($listing, [
            'minimum_sale_quantity' => 5, 'wholesale_min_quantity' => 10, 'wholesale_eligibility' => 'everyone',
        ])];
    }

    public function test_owner_changes_only_own_product_policy_and_public_reader_reflects_it(): void
    {
        $payload = $this->updatePayload();
        $this->ownerCall('PUT', $payload)->assertOk()->assertJsonPath('data.minimum_sale_quantity', 5)->assertJsonPath('data.wholesale_min_quantity', 10);
        $this->assertSame(5, (int) $this->anchors['a']->query('SELECT minimum_sale_quantity FROM online_store_listings WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['b']->query('SELECT minimum_sale_quantity FROM online_store_listings WHERE id=1')->fetchColumn());
        $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.minimum_sale_quantity', 5);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_audit_events')->fetchColumn());
        $this->assertSame(100.0, (float) $this->anchors['a']->query('SELECT normailPrice FROM products WHERE id=1')->fetchColumn());
    }

    public function test_global_sales_channel_is_separate_and_optimistically_locked(): void
    {
        $settings = $this->ownerCall()->assertOk()->json('data.settings');
        $body = ['expected_version' => $settings['version'], 'settings' => ['sales_mode' => 'wholesale']];
        $this->ownerCall('PUT', $body)->assertOk()->assertJsonPath('data.sales_mode', 'wholesale');
        $this->ownerCall('PUT', $body)->assertConflict();
        $this->assertSame('both', $this->anchors['b']->query('SELECT sales_mode FROM online_store_settings WHERE id=1')->fetchColumn());
    }

    public function test_stale_or_cross_store_version_cannot_write_and_default_apis_remain_closed(): void
    {
        $payload = $this->updatePayload();
        $this->ownerCall('PUT', $payload, 'b')->assertConflict();
        $this->ownerCall('PUT', $payload)->assertOk();
        $this->ownerCall('PUT', $payload)->assertConflict();
        $this->flushHeaders();
        $this->getJson('/api/online-store/listings', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertStatus(503);
    }

    public function test_mismatched_selectors_missing_session_and_revoked_owner_are_rejected(): void
    {
        $this->ownerCall('GET', [], 'a', $this->stores['b']->id)->assertForbidden();
        $this->flushHeaders();
        $this->getJson('/api/online-store/sales-policy')->assertUnauthorized();
        $this->memberships['a']->forceFill(['role' => 'manager'])->save();
        $this->ownerCall()->assertUnauthorized();
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->ownerCall()->assertForbidden();
    }

    public function test_invalid_quantities_eligibility_and_price_stock_writes_cannot_mutate(): void
    {
        $payload = $this->updatePayload();
        foreach ([['minimum_sale_quantity' => 0], ['minimum_sale_quantity' => 1000], ['wholesale_min_quantity' => 1.5],
            ['wholesale_eligibility' => 'self_approved'], ['stock' => 100], ['wholesalePrice' => 1]] as $invalid) {
            $this->ownerCall('PUT', array_replace($payload, ['listing' => array_replace($payload['listing'], $invalid)]))->assertUnprocessable();
        }
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT minimum_sale_quantity FROM online_store_listings WHERE id=1')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_audit_events')->fetchColumn());
    }
}
