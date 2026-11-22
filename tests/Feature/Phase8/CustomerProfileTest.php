<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Phase8OrdersTestCase;
use Tests\Support\Phase8ProfileSchema;

class CustomerProfileTest extends Phase8OrdersTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_profile_enabled', true);
        foreach ($this->stores as $key => $store) {
            Phase8ProfileSchema::create($this->anchors[$key]);
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_22_000005_create_online_store_customer_address_requests.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function profile(string $token, string $shop = 'a')
    {
        return $this->collection('GET', $shop, 'profile', $token)->assertOk();
    }

    private function draft(array $changes = []): array
    {
        return array_replace(['label' => 'المنزل', 'city_id' => 1, 'street_address' => 'Synthetic street 12', 'phone' => '+970599000222', 'is_default' => false, 'client_request_id' => (string) Str::uuid()], $changes);
    }

    private function address(string $token, array $changes = [], string $shop = 'a')
    {
        return $this->collection('POST', $shop, 'addresses', $token, $this->draft($changes))->assertCreated();
    }

    private function fields($snapshot, array $changes = []): array
    {
        return array_replace(array_intersect_key($snapshot->json('profile'), array_flip(['name', 'email', 'phone', 'sub_phone', 'revision'])), $changes);
    }

    public function test_profile_updates_contact_without_mutating_financial_customer_or_old_order(): void
    {
        $token = $this->ready();
        $db = $this->anchors['a'];
        $old = $db->query('SELECT * FROM customers')->fetchAll();
        $quote = $this->quote($token)->json('quote.id');
        $order = $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated()->json('order');
        $snap = $this->profile($token)->assertJsonMissingPath('profile.password');
        $data = $this->fields($snap, ['name' => 'Updated customer', 'phone' => '+970599001234', 'sub_phone' => '+970599001235']);
        $updated = $this->collection('PUT', 'a', 'profile', $token, $data)->assertOk()->assertJsonPath('user.name', 'Updated customer');
        $this->assertSame($old, $db->query('SELECT * FROM customers')->fetchAll());
        $this->orderCall('GET', 'a', 'orders/'.$order['id'], $token)->assertOk()->assertJsonPath('order.customer_name', $order['customer_name']);
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 1])->assertOk();
        $nextQuote = $this->quote($token)->assertJsonPath('quote.customer_name', 'Updated customer')->assertJsonPath('quote.customer_phone', '+970599001234')->json('quote.id');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $nextQuote])->assertCreated()
            ->assertJsonPath('order.customer_name', 'Updated customer')->assertJsonPath('order.customer_phone', '+970599001234');
        $count = $db->query('SELECT COUNT(*) FROM online_store_audit_events')->fetchColumn();
        $this->collection('PUT', 'a', 'profile', $token, $data)->assertOk();
        $this->assertSame($count, $db->query('SELECT COUNT(*) FROM online_store_audit_events')->fetchColumn());
        $this->collection('PUT', 'a', 'profile', $token, array_replace($data, ['name' => 'Stale']))->assertStatus(409);
    }

    public function test_email_requires_password_rejects_existing_identity_and_revokes_only_other_sessions(): void
    {
        $token = $this->ready();
        $other = $this->login();
        $snap = $this->profile($token);
        $data = $this->fields($snap, ['email' => 'changed@example.test']);
        $this->collection('PUT', 'a', 'profile', $token, $data)->assertUnprocessable();
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO users(id,email,type,deleted_at) VALUES(99,'TAKEN@example.test','Admin','2026-01-01')");
        $this->collection('PUT', 'a', 'profile', $token, array_replace($data, ['email' => 'taken@example.test', 'current_password' => 'sample-password']))->assertUnprocessable();
        $this->collection('PUT', 'a', 'profile', $token, $data + ['current_password' => 'sample-password'])->assertOk()->assertJsonPath('user.email', 'changed@example.test');
        $this->callStore('a', 'me', token: $token)->assertOk();
        $this->callStore('a', 'me', token: $other)->assertUnauthorized();
        $this->callStore('a', 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertUnauthorized();
        $this->callStore('a', 'login', ['email' => 'changed@example.test', 'password' => 'sample-password'])->assertOk();
        $audit = $db->query("SELECT after_values FROM online_store_audit_events WHERE entity_type='customer_profile'")->fetchColumn();
        $this->assertStringNotContainsString('changed@example', $audit);
        $this->assertStringNotContainsString('sample-password', $audit);
    }

    public function test_address_create_replay_default_and_soft_delete_never_resurrect(): void
    {
        $token = $this->ready();
        $draft = $this->draft();
        $first = $this->collection('POST', 'a', 'addresses', $token, $draft)->assertCreated()->assertJsonPath('addresses.0.is_default', true);
        $id = $first->json('address_id');
        $version = $first->json('addresses.0.revision');
        $this->collection('POST', 'a', 'addresses', $token, $draft)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('address_id', $id);
        $this->collection('POST', 'a', 'addresses', $token, array_replace($draft, ['label' => 'changed']))->assertStatus(409);
        $second = $this->address($token, ['label' => 'العمل'])->json('address_id');
        $this->collection('DELETE', 'a', 'addresses/'.$id, $token, ['revision' => $version])->assertOk()->assertJsonPath('addresses.0.id', $second)->assertJsonPath('addresses.0.is_default', true);
        $this->collection('DELETE', 'a', 'addresses/'.$id, $token, ['revision' => $version])->assertOk();
        $this->collection('POST', 'a', 'addresses', $token, $draft)->assertOk()->assertJsonCount(1, 'addresses')->assertJsonPath('address_id', $id);
        $snap = $this->profile($token);
        $this->collection('DELETE', 'a', 'addresses/'.$second, $token, ['revision' => $snap->json('addresses.0.revision')])->assertOk()->assertJsonCount(0, 'addresses')->assertJsonPath('profile.address', null)->assertJsonPath('profile.city_id', null);
    }

    public function test_address_revisions_default_switch_and_unknown_field_rejection(): void
    {
        $token = $this->ready();
        $first = $this->address($token);
        $id = $first->json('address_id');
        $second = $this->address($token, ['label' => 'العمل']);
        $two = $second->json('address_id');
        $draft = $this->draft(['label' => 'منزل جديد']);
        unset($draft['client_request_id']);
        $draft['revision'] = $first->json('addresses.0.revision');
        $updated = $this->collection('PUT', 'a', 'addresses/'.$id, $token, $draft)->assertOk()->assertJsonPath('addresses.0.label', 'منزل جديد');
        $this->collection('PUT', 'a', 'addresses/'.$id, $token, $draft)->assertOk();
        $this->collection('PUT', 'a', 'addresses/'.$id, $token, array_replace($draft, ['label' => 'Stale']))->assertStatus(409);
        $this->collection('DELETE', 'a', 'addresses/'.$id, $token, ['revision' => $draft['revision']])->assertStatus(409);
        $revision = collect($updated->json('addresses'))->firstWhere('id', $two)['revision'];
        $this->collection('PUT', 'a', 'addresses/'.$two.'/default', $token, ['revision' => $revision])->assertOk()->assertJsonPath('addresses.0.id', $two)->assertJsonPath('addresses.0.is_default', true)->assertJsonPath('addresses.1.is_default', false);
        $this->collection('POST', 'a', 'addresses', $token, $this->draft() + ['addressable_id' => 999])->assertUnprocessable();
        $this->collection('PUT', 'a', 'profile', $token, $this->fields($this->profile($token)) + ['type' => 'Admin'])->assertUnprocessable();
    }

    public function test_address_and_profile_are_isolated_by_store_account_and_morph_owner(): void
    {
        $a = $this->ready();
        $b = $this->ready('b');
        $one = $this->address($a);
        $two = $this->address($b, ['label' => 'B'], 'b');
        $this->assertSame($one->json('address_id'), $two->json('address_id'));
        $this->collection('GET', 'b', 'profile', $a)->assertUnauthorized();
        $this->anchors['a']->exec("INSERT INTO partner_addresses(id,addressable_type,addressable_id,label,city_id,street_address) VALUES(88,'App\\Models\\Seller',1,'Seller',1,'Synthetic seller')");
        $this->profile($a)->assertJsonCount(1, 'addresses');
        $this->collection('DELETE', 'a', 'addresses/88', $a, ['revision' => str_repeat('a', 64)])->assertNotFound();
        $this->callStore('a', 'register', $this->account(['email' => 'other@example.test']))->assertCreated();
        $other = $this->callStore('a', 'login', ['email' => 'other@example.test', 'password' => 'sample-password'])->assertOk()->json('token');
        $this->profile($other)->assertJsonCount(0, 'addresses');
        $this->collection('PUT', 'a', 'addresses/'.$one->json('address_id').'/default', $other, ['revision' => $one->json('addresses.0.revision')])->assertNotFound();
    }

    public function test_saved_checkout_revalidates_address_and_replay_preserves_new_cart(): void
    {
        $token = $this->ready();
        $created = $this->address($token);
        $id = $created->json('address_id');
        $revision = $created->json('addresses.0.revision');
        $this->orderCall('GET', 'a', 'checkout/options', $token)->assertOk()->assertJsonCount(1, 'saved_addresses');
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['address_id' => $id, 'city_id' => 1, 'address' => 'Injected'])->assertUnprocessable();
        $quote = $this->orderCall('POST', 'a', 'checkout/quote', $token, ['address_id' => $id])->assertOk()->assertJsonPath('quote.address_id', $id)->assertJsonPath('quote.customer_phone', '+970599000222')->json('quote.id');
        $draft = $this->draft(['street_address' => 'Changed synthetic street']);
        unset($draft['client_request_id']);
        $draft['revision'] = $revision;
        $edit = $this->collection('PUT', 'a', 'addresses/'.$id, $token, $draft)->assertOk();
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(409);
        $quote = $this->orderCall('POST', 'a', 'checkout/quote', $token, ['address_id' => $id])->assertOk()->json('quote.id');
        $order = $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated()->assertJsonPath('order.address', 'Changed synthetic street')->json('order.id');
        $this->collection('DELETE', 'a', 'addresses/'.$id, $token, ['revision' => $edit->json('addresses.0.revision')])->assertOk();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 1])->assertOk();
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertOk()->assertJsonPath('order.id', $order)->assertJsonPath('replayed', true);
        $this->collection('GET', 'a', 'collections', $token)->assertOk()->assertJsonCount(1, 'cart');
    }

    public function test_disabled_inactive_and_legacy_shiply_addresses_fail_closed_without_rewriting(): void
    {
        $token = $this->ready();
        $created = $this->address($token);
        $id = $created->json('address_id');
        $this->anchors['a']->exec('UPDATE partner_addresses SET shiply_city_id=77');
        $this->profile($token)->assertJsonPath('addresses.0.usable_for_checkout', false);
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['address_id' => $id])->assertNotFound();
        $this->assertSame(77, (int) $this->anchors['a']->query('SELECT shiply_city_id FROM partner_addresses')->fetchColumn());
        $this->anchors['a']->exec('UPDATE cities SET is_active=0');
        $this->collection('POST', 'a', 'addresses', $token, $this->draft())->assertUnprocessable();
        config()->set('platform.storefront_profile_enabled', false);
        $this->collection('GET', 'a', 'profile', $token)->assertStatus(503);
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['address_id' => $id])->assertStatus(503);
    }

    public function test_audit_failure_rolls_back_profile_session_revocation_address_default_and_ledger(): void
    {
        $token = $this->ready();
        $other = $this->login();
        $snap = $this->profile($token);
        $db = $this->anchors['a'];
        $db->exec("CREATE TRIGGER fail_profile_audit BEFORE INSERT ON online_store_audit_events WHEN NEW.entity_type IN ('customer_profile','customer_address') BEGIN SELECT RAISE(ABORT,'synthetic audit failure'); END");
        $this->collection('PUT', 'a', 'profile', $token, $this->fields($snap, ['email' => 'changed@example.test', 'current_password' => 'sample-password']))->assertStatus(500);
        $this->callStore('a', 'me', token: $other)->assertOk()->assertJsonPath('user.email', 'customer@example.test');
        $this->collection('POST', 'a', 'addresses', $token, $this->draft())->assertStatus(500);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM partner_addresses')->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM online_store_customer_address_requests')->fetchColumn());
    }

    public function test_deleted_address_and_changed_contact_require_review_before_first_confirmation(): void
    {
        $token = $this->ready();
        $created = $this->address($token);
        $id = $created->json('address_id');
        $quote = $this->orderCall('POST', 'a', 'checkout/quote', $token, ['address_id' => $id])->assertOk()->json('quote.id');
        $this->collection('DELETE', 'a', 'addresses/'.$id, $token, ['revision' => $created->json('addresses.0.revision')])->assertOk();
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(409);
        $quote = $this->quote($token)->json('quote.id');
        $this->collection('PUT', 'a', 'profile', $token, $this->fields($this->profile($token), ['phone' => '+970599005555']))->assertOk();
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(409);
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_address_creation_limit_and_read_bound_do_not_silently_truncate(): void
    {
        $token = $this->ready();
        $this->address($token);
        $db = $this->anchors['a'];
        for ($i = 2; $i <= 30; $i++) {
            $db->exec("INSERT INTO partner_addresses(id,addressable_type,addressable_id,label,city_id,street_address,is_default) SELECT {$i},addressable_type,addressable_id,'Synthetic',city_id,street_address,0 FROM partner_addresses WHERE id=1");
        }
        $this->collection('POST', 'a', 'addresses', $token, $this->draft())->assertUnprocessable();
        $this->profile($token)->assertJsonCount(30, 'addresses');
        for ($i = 31; $i <= 101; $i++) {
            $db->exec("INSERT INTO partner_addresses(id,addressable_type,addressable_id,label,city_id,street_address,is_default) SELECT {$i},addressable_type,addressable_id,'Synthetic',city_id,street_address,0 FROM partner_addresses WHERE id=1");
        }
        $this->collection('GET', 'a', 'profile', $token)->assertStatus(503);
    }

    public function test_exports_only_synthetic_profile_contract_for_flutter(): void
    {
        $exports = [];
        foreach (['a', 'b'] as $shop) {
            $token = $this->ready($shop);
            $created = $this->address($token, ['label' => 'منزل '.$shop], $shop);
            $exports[$shop] = ['profile' => $this->profile($token, $shop)->json(),
                'options' => $this->orderCall('GET', $shop, 'checkout/options', $token)->assertOk()->json(),
                'quote' => $this->orderCall('POST', $shop, 'checkout/quote', $token, ['address_id' => $created->json('address_id')])->assertOk()->json()];
        }
        $this->assertNotSame($exports['a']['profile']['store']['id'], $exports['b']['profile']['store']['id']);
        if (getenv('RETAIL_PHASE8_PROFILE_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/profile-contract.json'), json_encode($exports, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
    }
}
