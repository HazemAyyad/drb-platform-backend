<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase8CustomerTestCase;

class CustomerToolsTest extends Phase8CustomerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['notifications', 'account', 'information'] as $flag) {
            config()->set('platform.storefront_'.$flag.'_enabled', true);
        }
        foreach ($this->stores as $key => $store) {
            $db = $this->anchors[$key];
            $db->exec('CREATE TABLE admin_notifications(id INTEGER PRIMARY KEY,type TEXT,title TEXT,body TEXT,recipient_user_id INTEGER,data TEXT,is_read INTEGER DEFAULT 0,read_at TEXT,created_at TEXT,updated_at TEXT)');
            $db->exec("INSERT INTO admin_notifications(id,type,title,body,recipient_user_id,data,created_at) VALUES(1,'store_broadcast','Synthetic $key','Body',1,'{}','2026-11-23 00:00:00'),(2,'store_broadcast','Foreign','Secret',2,'{}','2026-11-23 00:00:00'),(3,'admin','Admin','Secret',1,'{}','2026-11-23 00:00:00'),(4,'store_broadcast','Hidden','Secret',1,'{\"_in_app_hidden\":true}','2026-11-23 00:00:00')");
            foreach (['whatsapp TEXT', 'terms_translations TEXT'] as $column) {
                $db->exec('ALTER TABLE online_store_settings ADD COLUMN '.$column);
            }
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_23_000002_add_storefront_public_information.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
            $db->prepare('UPDATE online_store_settings SET public_information=?,terms_translations=?,support_phone=?,whatsapp=?')->execute([json_encode(['about' => ['ar' => 'Synthetic about '.$key], 'help' => ['ar' => 'Synthetic help']]), json_encode(['ar' => 'Synthetic terms '.$key]), '+970599000111', '+970599000111']);
        }
    }

    private function ready(string $shop = 'a'): string
    {
        $this->create($shop);

        return $this->login($shop);
    }

    private function requestTool(string $method, string $resource, ?string $token, array $data = [], string $shop = 'a')
    {
        $this->flushHeaders();

        return $this->json($method, '/api/platform/customer/stores/store-'.$shop.'/'.$resource, $data, ['X-Store-ID' => $this->stores[$shop]->id, ...($token ? ['Authorization' => 'Bearer '.$token] : [])]);
    }

    public function test_notification_recipient_status_and_store_isolation_are_enforced(): void
    {
        $a = $this->ready();
        $b = $this->ready('b');
        $row = $this->requestTool('GET', 'notifications', $a)->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('unread_count', 1)->assertJsonPath('rows.0.title', 'Synthetic a');
        $this->assertArrayNotHasKey('recipient_user_id', $row->json('rows.0'));
        $this->assertArrayNotHasKey('data', $row->json('rows.0'));
        $this->requestTool('GET', 'notifications', $a, shop: 'b')->assertUnauthorized();
        $this->requestTool('GET', 'notifications', $b, shop: 'b')->assertOk()->assertJsonPath('rows.0.title', 'Synthetic b');
        $this->requestTool('POST', 'notifications/2/read', $a)->assertNotFound();
        $this->requestTool('POST', 'notifications/4/read', $a)->assertNotFound();
        $this->requestTool('POST', 'notifications/1/read', $a)->assertOk()->assertJsonPath('unread_count', 0);
        $stamp = $this->anchors['a']->query('SELECT read_at FROM admin_notifications WHERE id=1')->fetchColumn();
        $this->requestTool('POST', 'notifications/1/read', $a)->assertOk();
        $this->assertSame($stamp, $this->anchors['a']->query('SELECT read_at FROM admin_notifications WHERE id=1')->fetchColumn());
    }

    public function test_notification_pagination_is_bounded_and_get_never_marks_read(): void
    {
        $token = $this->ready();
        for ($i = 5; $i < 30; $i++) {
            $this->anchors['a']->exec("INSERT INTO admin_notifications(id,type,title,body,recipient_user_id,data) VALUES($i,'store_broadcast','N','Body',1,'{}')");
        }
        $first = $this->requestTool('GET', 'notifications', $token)->assertOk()->assertJsonCount(20, 'rows')->assertJsonPath('next_before_id', 10)->assertJsonPath('unread_count', 26);
        $this->requestTool('GET', 'notifications?before_id=10', $token)->assertOk()->assertJsonCount(6, 'rows')->assertJsonPath('next_before_id', null);
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT SUM(is_read) FROM admin_notifications')->fetchColumn());
    }

    public function test_deactivation_checks_password_confirmation_and_revokes_all_own_sessions_without_deleting_records(): void
    {
        $token = $this->ready();
        $second = $this->login();
        $this->requestTool('POST', 'account/deactivate', $token, ['confirmed' => true, 'current_password' => 'wrong'])->assertUnprocessable();
        $this->requestTool('POST', 'account/deactivate', $token, ['current_password' => 'sample-password'])->assertUnprocessable();
        $this->requestTool('POST', 'account/deactivate', $token, ['confirmed' => true, 'current_password' => 'sample-password'])->assertOk()->assertJsonPath('deactivated', true);
        foreach ([$token, $second] as $old) {
            $this->callStore('a', 'me', token: $old)->assertUnauthorized();
        }
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM customers')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT is_blocked FROM users')->fetchColumn());
    }

    public function test_password_change_requires_current_secret_and_reauthentication(): void
    {
        $token = $this->ready();
        $second = $this->login();
        $data = ['current_password' => 'sample-password', 'password' => 'updated-password', 'password_confirmation' => 'updated-password'];
        $this->requestTool('PUT', 'account/password', $token, array_replace($data, ['password_confirmation' => 'different']))->assertUnprocessable();
        $this->requestTool('PUT', 'account/password', $token, $data)->assertOk()->assertJsonPath('password_changed', true)->assertJsonPath('reauthenticate', true);
        foreach ([$token, $second] as $old) {
            $this->callStore('a', 'me', token: $old)->assertUnauthorized();
        }
        $this->callStore('a', 'login', ['email' => 'customer@example.test', 'password' => 'updated-password'])->assertOk();
    }

    public function test_tools_reject_selectors_admin_tokens_and_closed_flags(): void
    {
        $token = $this->ready();
        $this->requestTool('GET', 'notifications', $this->tokens['a'])->assertUnauthorized();
        $this->requestTool('GET', 'notifications', null)->assertUnauthorized();
        $this->requestTool('GET', 'notifications', $token, ['user_id' => 2])->assertForbidden();
        $this->requestTool('POST', 'account/deactivate', $token, ['confirmed' => true, 'current_password' => 'sample-password', 'store_uuid' => $this->stores['b']->id])->assertForbidden();
        config()->set('platform.storefront_notifications_enabled', false);
        $this->requestTool('GET', 'notifications', $token)->assertStatus(503);
        config()->set('platform.storefront_account_enabled', false);
        $this->requestTool('PUT', 'account/password', $token, [])->assertStatus(503);
    }

    public function test_information_is_shop_specific_and_does_not_invent_terms_or_card_payments(): void
    {
        foreach (['a', 'b'] as $key) {
            $this->getStore($key, 'information')->assertOk()->assertJsonPath('pages.about.ar', 'Synthetic about '.$key)->assertJsonPath('pages.terms.ar', 'Synthetic terms '.$key)->assertJsonPath('payment.cards', false);
        }
        $this->anchors['a']->exec('UPDATE online_store_settings SET public_information=NULL,terms_translations=NULL,cod_enabled=0');
        $result = $this->getStore('a', 'information')->assertOk()->assertJsonPath('payment.cod', false);
        $this->assertSame([], $result->json('pages.terms'));
    }

    public function test_export_synthetic_information_notifications_and_security_contracts(): void
    {
        $export = ['synthetic' => true, 'schema_version' => 1];
        foreach (['a', 'b'] as $key) {
            $token = $this->ready($key);
            $this->flushHeaders();
            foreach (['bootstrap', 'information', 'categories', 'catalog'] as $endpoint) {
                $export[$key][$endpoint] = json_decode($this->getStore($key, $endpoint)->assertOk()->getContent());
            }
            $export[$key]['notifications'] = json_decode($this->requestTool('GET', 'notifications', $token, shop: $key)->assertOk()->getContent());
            $export[$key]['read'] = json_decode($this->requestTool('POST', 'notifications/1/read', $token, shop: $key)->assertOk()->getContent());
        }
        if ($path = getenv('STORE_TOOLS_EXPORT')) {
            file_put_contents($path, json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        }
    }

    public function test_notification_destinations_are_local_owned_and_minimal_without_arbitrary_data(): void
    {
        $token = $this->ready();
        $db = $this->anchors['a'];
        foreach (['origin TEXT', 'origin_user_id INTEGER', 'partner_type TEXT', 'partner_id INTEGER'] as $column) {
            $db->exec('ALTER TABLE sales_orders ADD COLUMN '.$column);
        }
        $db->exec("INSERT INTO sales_orders(id,origin,origin_user_id,partner_type,partner_id) VALUES(1,'store',1,'customer',1),(2,'store',2,'customer',1),(3,'admin',1,'customer',1),(4,'store',1,'seller',1)");
        $db->exec('CREATE TABLE support_conversations(id INTEGER PRIMARY KEY,source TEXT,requester_user_id INTEGER,deleted_at TEXT)');
        $db->exec("INSERT INTO support_conversations VALUES(1,'online_store',1,NULL),(2,'online_store',2,NULL),(3,'employee',1,NULL)");
        $db->exec("INSERT INTO online_store_promotions(id,name,is_active,applies_to,scope) VALUES(1,'Public offer',1,'retail','global'),(2,'Wholesale only',1,'wholesale','global')");
        config()->set('platform.storefront_orders_enabled', true);
        config()->set('platform.storefront_support_enabled', true);
        $cases = [
            [['destination_type' => 'product', 'destination_id' => '1', 'internal_secret' => 'never emit'], ['destination_type' => 'listing', 'destination_id' => 1]],
            [['destination_type' => 'listing', 'destination_id' => 1], ['destination_type' => 'listing', 'destination_id' => 1]],
            [['destination_type' => 'category', 'destination_id' => 1], ['destination_type' => 'category', 'destination_id' => 1]],
            [['destination_type' => 'promotion', 'destination_id' => 1], ['destination_type' => 'promotion', 'destination_id' => 1]],
            [['destination_type' => 'order', 'destination_id' => 1], ['destination_type' => 'order', 'destination_id' => 1]],
            [['destination_type' => 'support_conversation', 'destination_id' => 1], ['destination_type' => 'support_conversation', 'destination_id' => 1]],
            [['destination_type' => 'url', 'destination_url' => 'https://shop.example/help'], ['destination_type' => 'url', 'destination_url' => 'https://shop.example/help']],
            [['destination_type' => 'home'], ['destination_type' => 'home']],
        ];
        $bundle = ['synthetic' => true, 'schema_version' => 1, 'destinations' => []];
        foreach ($cases as [$data,$expected]) {
            $db->prepare('UPDATE admin_notifications SET data=? WHERE id=1')->execute([json_encode($data)]);
            $response = $this->requestTool('GET', 'notifications', $token)->assertOk()->assertJsonPath('rows.0.destination', $expected);
            $this->assertStringNotContainsString('internal_secret', $response->getContent());
            $bundle['destinations'][] = json_decode($response->getContent());
            $bundle['reads'][] = json_decode($this->requestTool('POST', 'notifications/1/read', $token)->assertOk()->assertJsonPath('destination', $expected)->getContent());
        }
        foreach ([
            ['destination_type' => 'order', 'destination_id' => 2], ['destination_type' => 'order', 'destination_id' => 3], ['destination_type' => 'order', 'destination_id' => 4],
            ['destination_type' => 'support_conversation', 'destination_id' => 2], ['destination_type' => 'support_conversation', 'destination_id' => 3],
            ['destination_type' => 'product', 'destination_id' => 999], ['destination_type' => 'category', 'destination_id' => 999], ['destination_type' => 'promotion', 'destination_id' => 2],
            ['destination_type' => 'url', 'destination_url' => 'http://shop.example/'], ['destination_type' => 'url', 'destination_url' => 'https://secret:password@shop.example/'],
            ['destination_type' => 'listing', 'destination_id' => 1, 'store_uuid' => $this->stores['b']->id], ['destination_type' => 'admin', 'destination_id' => 1],
            ['destination_type' => 'listing', 'destination_id' => ['1']], ['destination_type' => 'listing', 'destination_id' => '1e0'],
        ] as $data) {
            $db->prepare('UPDATE admin_notifications SET data=? WHERE id=1')->execute([json_encode($data)]);
            $this->requestTool('GET', 'notifications', $token)->assertOk()->assertJsonPath('rows.0.destination', null);
        }
        $db->exec("UPDATE online_store_listings SET status='draft'");
        $db->prepare('UPDATE admin_notifications SET data=? WHERE id=1')->execute([json_encode(['destination_type' => 'product', 'destination_id' => 1])]);
        $this->requestTool('GET', 'notifications', $token)->assertOk()->assertJsonPath('rows.0.destination', null);
        $this->requestTool('POST', 'notifications/1/read', $token)->assertOk()->assertJsonPath('destination', null);
        $this->assertSame(1, (int) $db->query('SELECT SUM(is_read) FROM admin_notifications')->fetchColumn());
        if (getenv('RETAIL_PHASE8_DESTINATIONS_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/notification-destinations-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }
}
