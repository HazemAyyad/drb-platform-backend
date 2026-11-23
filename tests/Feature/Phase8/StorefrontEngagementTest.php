<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Phase8CustomerTestCase;

class StorefrontEngagementTest extends Phase8CustomerTestCase
{
    private const VISITOR = '11111111-1111-4111-8111-111111111111';

    private const SESSION = '22222222-2222-4222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_home_enabled', true);
        config()->set('platform.storefront_engagement_enabled', true);
        foreach ($this->stores as $key => $store) {
            $db = $this->anchors[$key];
            $db->exec('CREATE TABLE online_store_home_sections(id INTEGER PRIMARY KEY,key TEXT,section_type TEXT,title_translations TEXT,selection_mode TEXT,selection_config TEXT,is_visible INTEGER,sort_order INTEGER,view_count INTEGER DEFAULT 0)');
            $db->exec('CREATE TABLE online_store_home_section_items(id INTEGER PRIMARY KEY,home_section_id INTEGER,target_type TEXT,target_id INTEGER,sort_order INTEGER)');
            $db->exec('CREATE TABLE online_store_banners(id INTEGER PRIMARY KEY,image_path TEXT,title_translations TEXT,content_translations TEXT,is_active INTEGER,starts_at TEXT,ends_at TEXT,sort_order INTEGER,action_type TEXT,action_target_id INTEGER,action_url TEXT,click_count INTEGER DEFAULT 0)');
            $db->exec("INSERT INTO online_store_home_sections VALUES(1,'hero','hero','{}','dedicated_banners',NULL,1,0,0),(2,'products','custom','{}','manual',NULL,1,1,0)");
            $db->exec("INSERT INTO online_store_home_section_items VALUES(1,2,'listing',1,0)");
            $db->exec("INSERT INTO online_store_banners VALUES(1,'','{}','{}',1,NULL,NULL,0,'listing',1,NULL,0)");
            $db->exec('CREATE TABLE online_store_popup_campaigns(id INTEGER PRIMARY KEY,name TEXT,image_path TEXT,title_translations TEXT,content_translations TEXT,button_translations TEXT,theme TEXT,audience_type TEXT,audience_days INTEGER,display_frequency TEXT,action_type TEXT,action_target_id INTEGER,action_url TEXT,is_active INTEGER,starts_at TEXT,ends_at TEXT,priority INTEGER,created_at TEXT,updated_at TEXT)');
            $db->exec('CREATE TABLE online_store_popup_events(id INTEGER PRIMARY KEY,campaign_id INTEGER,user_id INTEGER,visitor_hash TEXT,session_hash TEXT,event_type TEXT,occurred_at TEXT,created_at TEXT,updated_at TEXT)');
            $db->prepare("INSERT INTO online_store_popup_campaigns VALUES(1,'Synthetic',?,?,'{}',?,'brand','all',7,'once','listing',1,NULL,1,NULL,NULL,10,NULL,NULL)")->execute(['tenants/'.$store->id.'/public/popup.png', json_encode(['ar' => 'حملة '.$key, 'en' => 'Campaign '.$key]), json_encode(['ar' => 'افتح المنتج', 'en' => 'Open product'])]);
            $db->exec('ALTER TABLE sales_orders ADD COLUMN origin TEXT');
            $db->exec('ALTER TABLE sales_orders ADD COLUMN origin_user_id INTEGER');
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_23_000009_create_storefront_engagement_receipts.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function engagement(string $method = 'GET', array $data = [], string $shop = 'a', ?string $token = null, string $visitor = self::VISITOR, string $session = self::SESSION)
    {
        $this->flushHeaders();

        return $this->json($method, '/api/platform/'.($token ? 'customer' : 'public').'/stores/store-'.$shop.'/engagement', $data,
            ['X-Store-ID' => $this->stores[$shop]->id, 'X-Store-Visitor-ID' => $visitor, 'X-Store-Session-ID' => $session, ...($token ? ['Authorization' => 'Bearer '.$token] : [])]);
    }

    private function event(array $read, string $type, array $data = []): array
    {
        return ['client_request_id' => (string) Str::uuid(), 'event_receipt' => $read['event_receipt'], 'event_type' => $type] + $data;
    }

    public function test_get_is_read_only_and_explicit_events_are_scoped_and_idempotent(): void
    {
        $read = $this->engagement()->assertOk()->assertJsonPath('popup_campaign.title_translations.ar', 'حملة a')->json();
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_popup_events')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT SUM(view_count) FROM online_store_home_sections')->fetchColumn());
        $data = $this->event($read, 'home_view', ['section_ids' => [1, 2]]);
        $this->engagement('POST', $data)->assertOk()->assertJsonPath('replayed', false);
        $this->engagement('POST', $data)->assertOk()->assertJsonPath('replayed', true);
        $this->engagement('POST', array_replace($data, ['section_ids' => [1]]))->assertStatus(409);
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT SUM(view_count) FROM online_store_home_sections')->fetchColumn());
        $click = $this->event($read, 'banner_click', ['target_id' => 1]);
        $this->engagement('POST', $click)->assertOk();
        $this->engagement('POST', $click)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT click_count FROM online_store_banners')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT SUM(view_count) FROM online_store_home_sections')->fetchColumn());
        $this->engagement('POST', $data, shop: 'b')->assertForbidden();
        $this->engagement('POST', $this->event($read, 'home_view', ['section_ids' => [99]]))->assertUnprocessable();
    }

    public function test_popup_frequencies_and_dismiss_follow_the_original_authority(): void
    {
        $read = $this->engagement()->assertOk()->json();
        $data = $this->event($read, 'impression', ['target_id' => 1]);
        $this->engagement('POST', $data)->assertOk();
        $this->engagement('POST', $data)->assertOk();
        $this->engagement()->assertOk()->assertJsonPath('popup_campaign', null);
        $this->engagement('POST', $this->event($read, 'click', ['target_id' => 1]))->assertOk();
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_popup_events')->fetchColumn());
        $this->anchors['a']->exec("UPDATE online_store_popup_campaigns SET display_frequency='once_per_session'");
        $otherSession = (string) Str::uuid();
        $this->engagement(session: $otherSession)->assertOk()->assertJsonPath('popup_campaign.id', 1);
        $this->anchors['a']->exec("UPDATE online_store_popup_campaigns SET display_frequency='always'");
        $this->engagement()->assertOk()->assertJsonPath('popup_campaign.id', 1);
        $this->engagement('POST', $this->event($read, 'dismiss', ['target_id' => 1]))->assertOk();
        $this->engagement(session: $otherSession)->assertOk()->assertJsonPath('popup_campaign', null);
        $this->engagement(shop: 'b')->assertOk()->assertJsonPath('popup_campaign.title_translations.en', 'Campaign b');
    }

    public function test_audience_is_derived_from_the_verified_account_and_not_supplied_customer_fields(): void
    {
        $this->create();
        $token = $this->login();
        $this->anchors['a']->exec("UPDATE online_store_popup_campaigns SET audience_type='registered'");
        $this->engagement()->assertOk()->assertJsonPath('popup_campaign', null);
        $private = $this->engagement(token: $token)->assertOk()->assertJsonPath('user_id', 1)->assertJsonPath('popup_campaign.id', 1)->json();
        $this->engagement('POST', $this->event($private, 'impression', ['target_id' => 1]))->assertForbidden();
        $this->engagement('POST', $this->event($private, 'impression', ['target_id' => 1]), token: $token)->assertOk();
        $this->engagement('GET', ['user_id' => 1])->assertUnprocessable();
        $this->engagement(token: $this->tokens['a'])->assertUnauthorized();
        $this->anchors['a']->exec("DELETE FROM online_store_popup_events; UPDATE online_store_popup_campaigns SET audience_type='no_orders'");
        $this->engagement(token: $token)->assertOk()->assertJsonPath('popup_campaign.id', 1);
        $this->anchors['a']->exec("INSERT INTO sales_orders(id,origin,origin_user_id) VALUES(1,'store',1)");
        $this->engagement(token: $token)->assertOk()->assertJsonPath('popup_campaign', null);
        $this->anchors['a']->exec("UPDATE online_store_popup_campaigns SET audience_type='customers'");
        $this->engagement(token: $token)->assertOk()->assertJsonPath('popup_campaign.id', 1);
    }

    public function test_expired_changed_and_forged_receipts_never_mutate_counters_and_late_replays_remain_idempotent(): void
    {
        $read = $this->engagement()->assertOk()->json();
        $accepted = $this->event($read, 'banner_click', ['target_id' => 1]);
        $this->engagement('POST', $accepted)->assertOk();
        $this->engagement('POST', $this->event($read, 'impression', ['target_id' => 1]), visitor: (string) Str::uuid())->assertForbidden();
        $bad = $this->event($read, 'banner_click', ['target_id' => 1]);
        $bad['event_receipt'] = 'forged';
        $this->engagement('POST', $bad)->assertUnprocessable();
        $this->anchors['a']->exec('UPDATE online_store_banners SET is_active=0');
        $this->engagement('POST', $this->event($read, 'banner_click', ['target_id' => 1]))->assertStatus(409);
        $this->travel(16)->minutes();
        $this->engagement('POST', $this->event($read, 'home_view', ['section_ids' => [1]]))->assertStatus(409);
        $this->engagement('POST', $accepted)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT click_count FROM online_store_banners')->fetchColumn());
    }

    public function test_event_limits_flags_and_transaction_rollback_are_enforced(): void
    {
        $read = $this->engagement()->assertOk()->json();
        $this->anchors['a']->exec("CREATE TRIGGER deny_engagement BEFORE INSERT ON online_store_engagement_receipts BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
        $this->engagement('POST', $this->event($read, 'banner_click', ['target_id' => 1]))->assertStatus(500);
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT click_count FROM online_store_banners')->fetchColumn());
        $this->anchors['a']->exec('DROP TRIGGER deny_engagement');
        for ($i = 0; $i < 30; $i++) {
            $this->engagement('POST', $this->event($read, 'banner_click', ['target_id' => 1]))->assertOk();
        }
        $this->engagement('POST', $this->event($read, 'banner_click', ['target_id' => 1]))->assertStatus(429);
        $this->engagement(visitor: 'bad')->assertUnprocessable();
        config()->set('platform.storefront_engagement_enabled', false);
        $this->engagement()->assertStatus(503);
        $this->anchors['b']->exec('UPDATE online_store_settings SET maintenance_mode=1');
        $this->engagement(shop: 'b')->assertForbidden();
    }

    public function test_export_is_only_synthetic_bound_read_and_receipts(): void
    {
        $bundle = ['synthetic' => true, 'schema' => 1];
        foreach (['a', 'b'] as $shop) {
            $read = $this->engagement(shop: $shop)->assertOk();
            $bundle[$shop]['engagement'] = json_decode($read->getContent());
            foreach (['bootstrap', 'home', 'categories', 'catalog'] as $endpoint) {
                $bundle[$shop][$endpoint] = json_decode($this->getStore($shop, $endpoint)->assertOk()->getContent());
            }
            $data = $this->event($read->json(), 'impression', ['target_id' => 1]);
            $bundle[$shop]['event'] = json_decode($this->engagement('POST', $data, shop: $shop)->assertOk()->getContent());
            $this->create($shop);
            $login = $this->callStore($shop, 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertOk();
            $bundle[$shop]['login'] = json_decode($login->getContent());
            $bundle[$shop]['me'] = json_decode($this->callStore($shop, 'me', token: $login->json('token'))->assertOk()->getContent());
            $bundle[$shop]['private_engagement'] = json_decode($this->engagement(shop: $shop, token: $login->json('token'), visitor: (string) Str::uuid())->assertOk()->getContent());
        }
        if (getenv('RETAIL_PHASE8_ENGAGEMENT_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/engagement-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }
}
