<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase8CustomerSchema;
use Tests\Support\Phase8StorefrontTestCase;

class CustomerSessionTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_auth_enabled', true);
        foreach ($this->stores as $key => $store) {
            Phase8CustomerSchema::create($this->anchors[$key]);
            // Apply the actual new migration, exclusively to anchored RAM PDOs.
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_22_000001_create_online_store_customer_sessions.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function account(array $replace = []): array
    {
        return array_replace(['email' => 'customer@example.test', 'phone_number' => '+970599000111',
            'password' => 'sample-password', 'password_confirmation' => 'sample-password'], $replace);
    }

    private function callStore(string $key, string $action, array $body = [], ?string $token = null)
    {
        $headers = ['X-Store-ID' => $this->stores[$key]->id];
        if ($token) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        $this->flushHeaders();
        $uri = '/api/platform/customer/stores/store-'.$key.'/'.$action;

        return strtok($action, '?') === 'me' ? $this->getJson($uri, $headers) : $this->postJson($uri, $body, $headers);
    }

    private function login(string $key = 'a'): string
    {
        return $this->callStore($key, 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertOk()->json('token');
    }

    private function create(string $key = 'a'): void
    {
        $this->callStore($key, 'register', $this->account())->assertCreated()->assertJsonPath('registered', true);
    }

    public function test_registration_reuses_onboarding_without_admin_privileges_or_plaintext_tokens(): void
    {
        $response = $this->callStore('a', 'register', $this->account(['email' => '  CUSTOMER@example.test  ']))->assertCreated();
        $this->assertArrayNotHasKey('token', $response->json());
        $db = $this->anchors['a'];
        $user = $db->query('SELECT * FROM users')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('customer@example.test', $user['email']);
        $this->assertSame('User', $user['type']);
        $this->assertNotSame('sample-password', $user['password']);
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM online_store_account_links WHERE role='customer' AND status='active'")->fetchColumn());
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM online_store_audit_events')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $token = $this->login();
        $saved = $db->query('SELECT * FROM online_store_customer_sessions')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(hash('sha256', $token), $saved['token_hash']);
        $this->assertSame($this->stores['a']->id, $saved['store_uuid']);
        $this->callStore('a', 'me', token: $token)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('user.id', 1)->assertJsonPath('user.email', 'customer@example.test')->assertJsonMissingPath('user.password');
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame('mysql', DB::getDefaultConnection());
    }

    public function test_colliding_user_ids_and_emails_cannot_transfer_sessions_between_shops(): void
    {
        $this->create('a');
        $this->create('b');
        $a = $this->login('a');
        $b = $this->login('b');
        $this->assertNotSame($a, $b);
        $this->callStore('a', 'me', token: $a)->assertOk()->assertJsonPath('user.id', 1);
        $this->callStore('b', 'me', token: $b)->assertOk()->assertJsonPath('user.id', 1);
        $before = count($this->queries);
        $this->callStore('b', 'me', token: $a)->assertUnauthorized();
        $this->assertCount($before, $this->queries, 'Reject a foreign token before database lookup.');
        $forged = str_replace($this->stores['a']->id, $this->stores['b']->id, $a);
        $this->callStore('b', 'me', token: $forged)->assertUnauthorized();
        $this->callStore('b', 'logout', token: $a)->assertUnauthorized();
        $this->callStore('a', 'me', token: $a)->assertOk();
    }

    public function test_logout_revokes_only_the_current_session_and_expiry_is_enforced(): void
    {
        $this->create();
        $a = $this->login();
        $second = $this->login();
        $this->callStore('a', 'logout', token: $a)->assertOk()->assertJsonPath('logged_out', true);
        $this->callStore('a', 'me', token: $a)->assertUnauthorized();
        $this->callStore('a', 'me', token: $second)->assertOk();
        $this->anchors['a']->exec("UPDATE online_store_customer_sessions SET expires_at='2000-01-01 00:00:00'");
        $this->callStore('a', 'me', token: $second)->assertUnauthorized();
    }

    public function test_admin_legacy_and_central_tokens_never_become_customer_sessions(): void
    {
        $this->create();
        $token = $this->login();
        foreach ([$this->tokens['a'], 'rps_fake', '1|legacy-token', 'invalid'] as $bad) {
            $this->callStore('a', 'me', token: $bad)->assertUnauthorized();
        }
        $this->anchors['a']->exec("UPDATE users SET type='admin'");
        $this->callStore('a', 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertUnauthorized();
        $this->callStore('a', 'me', token: $token)->assertUnauthorized();
        $this->getJson('/api/platform/me', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->postJson('/Auth/CheckUser', [], ['Authorization' => 'Bearer '.$token])->assertStatus(503);
    }

    public function test_blocked_deleted_suspended_link_and_cancelled_customer_are_denied(): void
    {
        $this->create();
        $token = $this->login();
        foreach ([['users', 'is_blocked=1', 'is_blocked=0'], ['users', "deleted_at='2026-01-01'", 'deleted_at=NULL'],
            ['online_store_account_links', "status='suspended'", "status='active'"], ['customers', 'is_canceled=1', 'is_canceled=0']] as [$table, $off, $on]) {
            $this->anchors['a']->exec('UPDATE '.$table.' SET '.$off);
            $this->callStore('a', 'me', token: $token)->assertUnauthorized();
            $this->callStore('a', 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertUnauthorized();
            $this->anchors['a']->exec('UPDATE '.$table.' SET '.$on);
        }
    }

    public function test_privilege_and_selector_injection_duplicate_and_invalid_registration_are_rejected(): void
    {
        $this->callStore('a', 'register', $this->account(['type' => 'admin']))->assertUnprocessable();
        $this->callStore('a', 'register', $this->account(['store_id' => $this->stores['b']->id]))->assertForbidden();
        $this->callStore('a', 'register', $this->account(['password_confirmation' => 'different']))->assertUnprocessable();
        $this->create();
        $this->callStore('a', 'register', $this->account())->assertUnprocessable();
        $token = $this->login();
        $this->callStore('a', 'me?user_id=2', token: $token)->assertForbidden();
        $this->callStore('a', 'logout', ['user_id' => 2], token: $token)->assertForbidden();
        $this->callStore('a', 'me', token: $token)->assertOk();
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function test_register_failure_rolls_back_user_customer_and_link_and_restores_context(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER fail_link BEFORE INSERT ON online_store_account_links BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
        $this->callStore('a', 'register', $this->account())->assertStatus(500);
        foreach (['users', 'customers', 'online_store_account_links'] as $table) {
            $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM '.$table)->fetchColumn());
        }
        $this->assertFalse(app(TenantContext::class)->active());
        $this->create('b');
    }

    public function test_flags_suspension_and_maintenance_close_customer_access(): void
    {
        $this->create();
        $token = $this->login();
        config()->set('platform.storefront_auth_enabled', false);
        $this->callStore('a', 'me', token: $token)->assertStatus(503);
        config()->set('platform.storefront_auth_enabled', true);
        $this->stores['a']->forceFill(['status' => 'suspended'])->save();
        $this->callStore('a', 'me', token: $token)->assertForbidden();
        $this->stores['a']->forceFill(['status' => 'active'])->save();
        $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=1');
        $this->callStore('a', 'me', token: $token)->assertForbidden();
        $this->callStore('a', 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertForbidden();
    }

    public function test_failed_login_is_rate_limited_per_store_and_identity(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->callStore('a', 'login', ['email' => 'absent@example.test', 'password' => 'wrong'])->assertUnauthorized();
        }
        $this->callStore('a', 'login', ['email' => 'absent@example.test', 'password' => 'wrong'])->assertStatus(429);
        $this->callStore('b', 'login', ['email' => 'absent@example.test', 'password' => 'wrong'])->assertUnauthorized();
    }

    public function test_password_change_invalidates_an_existing_session(): void
    {
        $this->create();
        $token = $this->login();
        $this->anchors['a']->exec("UPDATE users SET password='a changed credential hash'");
        $this->callStore('a', 'me', token: $token)->assertUnauthorized();
    }

    public function test_export_synthetic_customer_contract_with_non_usable_token_placeholders(): void
    {
        $bundle = ['synthetic' => true, 'tokens_redacted' => true, 'schema' => 1];
        foreach (['a', 'b'] as $key) {
            foreach (['bootstrap', 'catalog', 'categories'] as $endpoint) {
                $bundle[$key][$endpoint] = $this->getStore($key, $endpoint)->assertOk()->json();
            }
            $this->flushHeaders();
            $bundle[$key]['register'] = $this->callStore($key, 'register', $this->account())->assertCreated()->json();
            $login = $this->callStore($key, 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertOk()->json();
            $bundle[$key]['me'] = $this->callStore($key, 'me', token: $login['token'])->assertOk()->json();
            $login['token'] = 'rsc_'.$this->stores[$key]->id.'.'.str_repeat('a', 64);
            $bundle[$key]['login'] = $login;
            $this->callStore($key, 'me', token: $login['token'])->assertUnauthorized();
        }
        if (getenv('RETAIL_PHASE8_AUTH_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/customer-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }
}
