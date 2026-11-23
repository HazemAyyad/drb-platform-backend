<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Phase8CustomerTestCase;
use Tests\Support\Phase8OrderSchema;

class ProductReviewsTest extends Phase8CustomerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_reviews_enabled', true);
        config()->set('platform.storefront_links_enabled', true);
        foreach ($this->stores as $key => $store) {
            $db = $this->anchors[$key];
            Phase8OrderSchema::create($db);
            foreach (['customer_id INTEGER', 'user_id INTEGER', 'sales_order_id INTEGER', 'comment TEXT', 'is_verified_purchase INTEGER DEFAULT 0',
                'moderated_by INTEGER', 'moderated_at TEXT', 'moderation_reason TEXT', 'created_at TEXT', 'updated_at TEXT'] as $column) {
                $db->exec('ALTER TABLE online_store_reviews ADD COLUMN '.$column);
            }
            $db->exec('UPDATE online_store_listings SET id=42');
            $db->exec('UPDATE online_store_category_listing SET online_store_listing_id=42');
            $db->exec('UPDATE online_store_media_presentations SET online_store_listing_id=42');
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_23_000001_create_online_store_customer_review_requests.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function requestReview(string $method, ?string $token = null, array $data = [], string $shop = 'a', string $suffix = '', int $listing = 42)
    {
        $this->flushHeaders();

        return $this->json($method, '/api/platform/customer/stores/store-'.$shop.'/products/'.$listing.'/reviews'.$suffix, $data,
            ['X-Store-ID' => $this->stores[$shop]->id, ...($token ? ['Authorization' => 'Bearer '.$token] : [])]);
    }

    private function ready(string $shop = 'a'): string
    {
        $this->create($shop);

        return $this->login($shop);
    }

    private function draft(array $replace = []): array
    {
        return array_replace(['rating' => 4, 'comment' => 'تقييم تجريبي', 'client_request_id' => (string) Str::uuid()], $replace);
    }

    private function publicReviews(string $shop = 'a', string $query = '')
    {
        $this->flushHeaders();

        return $this->getStore($shop, 'products/42/reviews'.$query);
    }

    public function test_pending_review_is_private_and_retries_create_exactly_one_row(): void
    {
        $token = $this->ready();
        $draft = $this->draft(['comment' => '0']);
        $first = $this->requestReview('POST', $token, $draft)->assertCreated()->assertJsonPath('source_listing_id', 42)
            ->assertJsonPath('source_product_id', 1)->assertJsonPath('review.status', 'pending')->assertJsonPath('review.is_verified_purchase', false);
        $this->requestReview('POST', $token, $draft)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('review.id', $first->json('review.id'));
        $this->requestReview('POST', $token, array_replace($draft, ['rating' => 5]))->assertConflict();
        $this->requestReview('POST', $token, $this->draft())->assertConflict();
        $this->publicReviews()->assertOk()->assertJsonCount(0, 'rows');
        $this->requestReview('GET', $token)->assertOk()->assertJsonPath('review.comment', $draft['comment']);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_reviews')->fetchColumn());
    }

    public function test_pending_edits_require_current_revision_owner_and_same_product(): void
    {
        $token = $this->ready();
        $first = $this->requestReview('POST', $token, $this->draft())->assertCreated()->json('review');
        $update = $this->draft(['rating' => 5, 'revision' => $first['revision']]);
        $this->requestReview('PUT', $token, $update, suffix: '/1')->assertOk()->assertJsonPath('review.rating', 5);
        $this->requestReview('PUT', $token, $update, suffix: '/1')->assertOk()->assertJsonPath('replayed', true);
        $this->requestReview('PUT', $token, array_replace($update, ['client_request_id' => (string) Str::uuid()]), suffix: '/1')->assertConflict();
        $this->anchors['a']->exec('UPDATE online_store_reviews SET user_id=999 WHERE id=1');
        $this->requestReview('GET', $token)->assertOk()->assertJsonPath('review', null);
        $this->requestReview('PUT', $token, $update, suffix: '/1')->assertNotFound();
        $this->anchors['a']->exec("UPDATE online_store_reviews SET user_id=1,status='published' WHERE id=1");
        $fresh = $this->requestReview('GET', $token)->assertOk()->json('review');
        $this->requestReview('PUT', $token, $this->draft(['revision' => $fresh['revision']]), suffix: '/1')->assertConflict();
    }

    public function test_same_numeric_ids_in_two_stores_never_cross_and_customer_fields_cannot_moderate(): void
    {
        $a = $this->ready();
        $b = $this->ready('b');
        $this->requestReview('POST', $a, $this->draft(['comment' => 'A only']))->assertCreated();
        $this->requestReview('POST', $b, $this->draft(['comment' => 'B only']), 'b')->assertCreated()->assertJsonPath('review.id', 1);
        $this->requestReview('GET', $a, shop: 'b')->assertUnauthorized();
        $this->requestReview('GET', $b, shop: 'b')->assertOk()->assertJsonPath('review.comment', 'B only');
        foreach (['status' => 'published', 'user_id' => 999, 'customer_id' => 2, 'product_id' => 2, 'is_verified_purchase' => true, 'sales_order_id' => 1] as $field => $value) {
            $this->requestReview('POST', $a, $this->draft([$field => $value]))->assertStatus(in_array($field, ['user_id', 'customer_id']) ? 403 : 422);
        }
        $this->requestReview('POST', $this->tokens['a'], $this->draft())->assertUnauthorized();
        $this->requestReview('POST', null, $this->draft())->assertUnauthorized();
    }

    public function test_public_reads_filter_status_bound_cursor_and_do_not_refresh_badge_columns(): void
    {
        $token = $this->ready();
        $this->requestReview('POST', $token, $this->draft())->assertCreated();
        $db = $this->anchors['a'];
        $db->exec("UPDATE online_store_reviews SET status='published',is_verified_purchase=1,sales_order_id=777 WHERE id=1");
        for ($id = 2; $id <= 24; $id++) {
            $db->exec("INSERT INTO online_store_reviews(id,product_id,user_id,customer_id,rating,status,comment,created_at) VALUES($id,1,1,1,4,'published','Public synthetic','2026-11-23 00:00:00')");
        }
        $db->exec("INSERT INTO online_store_reviews(id,product_id,user_id,customer_id,rating,status,comment) VALUES(25,1,1,1,1,'rejected','Private rejection')");
        $first = $this->publicReviews()->assertOk()->assertJsonCount(20, 'rows')->assertJsonPath('next_before_id', 5);
        $next = $this->publicReviews(query: '?before_id=5')->assertOk()->assertJsonCount(4, 'rows')->assertJsonPath('next_before_id', null);
        $next->assertJsonPath('rows.3.is_verified_purchase', false);
        foreach (['user_id', 'customer_id', 'sales_order_id', 'moderation_reason', 'revision', 'email'] as $field) {
            $this->assertArrayNotHasKey($field, $first->json('rows.0'));
        }
        $this->assertSame(1, (int) $db->query('SELECT is_verified_purchase FROM online_store_reviews WHERE id=1')->fetchColumn());
        $this->requestReview('GET', $token)->assertOk()->assertJsonPath('review.status', 'rejected');
        $this->publicReviews(query: '?before_id=0')->assertUnprocessable();
        $this->publicReviews(query: '?status=pending')->assertUnprocessable();
    }

    public function test_verified_badge_tracks_remaining_delivered_purchase_without_mutating_the_review(): void
    {
        $token = $this->ready();
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO sales_orders(id,status,customer_id) VALUES(1,'delivered',1)");
        $db->exec('INSERT INTO sales_order_items(id,sales_order_id,product_id,is_hidden,quantity,delivered_qty,returned_qty) VALUES(1,1,1,0,2,2,0)');
        $this->requestReview('POST', $token, $this->draft())->assertCreated()->assertJsonPath('review.is_verified_purchase', true);
        $db->exec("UPDATE online_store_reviews SET status='published'");
        $this->publicReviews()->assertOk()->assertJsonPath('rows.0.is_verified_purchase', true);
        $db->exec('UPDATE sales_order_items SET returned_qty=2');
        $this->publicReviews()->assertOk()->assertJsonPath('rows.0.is_verified_purchase', false);
        $this->assertSame(1, (int) $db->query('SELECT is_verified_purchase FROM online_store_reviews')->fetchColumn());
    }

    public function test_flags_selectors_listing_visibility_and_maintenance_fail_closed(): void
    {
        $token = $this->ready();
        $this->requestReview('POST', $token, $this->draft(['store_uuid' => $this->stores['b']->id]))->assertForbidden();
        $this->requestReview('POST', $token, $this->draft(['rating' => 6]))->assertUnprocessable();
        $this->requestReview('POST', $token, $this->draft(['comment' => str_repeat('x', 5001)]))->assertUnprocessable();
        $this->requestReview('POST', $token, $this->draft(), listing: 1)->assertNotFound();
        $this->anchors['a']->exec("UPDATE online_store_listings SET status='draft'");
        $this->requestReview('GET', $token)->assertNotFound();
        $this->publicReviews()->assertNotFound();
        $this->anchors['a']->exec("UPDATE online_store_listings SET status='published'");
        $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=1');
        $this->requestReview('POST', $token, $this->draft())->assertForbidden();
        config()->set('platform.storefront_reviews_enabled', false);
        $this->publicReviews('b')->assertStatus(503);
        $this->getStore('b', 'bootstrap')->assertOk()->assertJsonPath('capabilities.product_reviews', false);
    }

    public function test_receipt_failure_rolls_back_review_and_replay_survives_moderation(): void
    {
        $token = $this->ready();
        $db = $this->anchors['a'];
        $db->exec("CREATE TRIGGER fail_review_receipt BEFORE INSERT ON online_store_customer_review_requests BEGIN SELECT RAISE(ABORT,'synthetic receipt failure'); END");
        $draft = $this->draft();
        $this->requestReview('POST', $token, $draft)->assertStatus(500);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM online_store_reviews')->fetchColumn());
        $db->exec('DROP TRIGGER fail_review_receipt');
        $this->requestReview('POST', $token, $draft)->assertCreated();
        $db->exec("UPDATE online_store_reviews SET status='published'");
        $this->requestReview('POST', $token, $draft)->assertOk()->assertJsonPath('review.status', 'published')->assertJsonPath('replayed', true);
    }

    public function test_export_synthetic_public_owner_and_mutation_contracts(): void
    {
        $export = ['synthetic' => true, 'schema_version' => 1];
        foreach (['a', 'b'] as $key) {
            $token = $this->ready($key);
            $this->flushHeaders();
            $export[$key]['bootstrap'] = json_decode($this->getStore($key, 'bootstrap')->assertOk()->getContent());
            foreach (['catalog', 'categories'] as $endpoint) {
                $this->flushHeaders();
                $export[$key][$endpoint] = json_decode($this->getStore($key, $endpoint)->assertOk()->getContent());
            }
            $this->flushHeaders();
            $export[$key]['product'] = json_decode($this->getStore($key, 'products/42')->assertOk()->getContent());
            $export[$key]['owner_empty'] = json_decode($this->requestReview('GET', $token, shop: $key)->assertOk()->getContent());
            $export[$key]['created'] = json_decode($this->requestReview('POST', $token, $this->draft(['comment' => 'Synthetic '.$key]), $key)->assertCreated()->getContent());
            $export[$key]['owner'] = json_decode($this->requestReview('GET', $token, shop: $key)->assertOk()->getContent());
            $this->anchors[$key]->exec("UPDATE online_store_reviews SET status='published'");
            $export[$key]['published'] = json_decode($this->publicReviews($key)->assertOk()->getContent());
        }
        if ($path = getenv('STORE_REVIEWS_EXPORT')) {
            file_put_contents($path, json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        }
    }
}
