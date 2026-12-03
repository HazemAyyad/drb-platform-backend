<?php

namespace Tests\Feature\Phase9;

use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class InventoryWebScopeTest extends Phase8StorefrontTestCase
{
    private string $sessionRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionRoot = 'F:/retail-platform-build-cache/inventory-web-session-tests/'.Str::uuid();
        File::ensureDirectoryExists($this->sessionRoot);
        config()->set('session.files', $this->sessionRoot);
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            $this->anchors[$key]->exec('ALTER TABLE users ADD COLUMN inventory_web_role TEXT');
            $this->anchors[$key]->exec('ALTER TABLE products ADD COLUMN inventory_web_image TEXT');
            $this->anchors[$key]->exec('CREATE TABLE inventory_web_counts(id INTEGER PRIMARY KEY,session_id INTEGER,product_id INTEGER,place TEXT,status TEXT)');
            $this->anchors[$key]->exec('CREATE TABLE inventory_web_events(id INTEGER PRIMARY KEY,user_id INTEGER,product_id INTEGER,action TEXT,details TEXT,created_at TEXT,updated_at TEXT)');
            $this->anchors[$key]->exec('CREATE TABLE inventory_count_sessions(id INTEGER PRIMARY KEY,name TEXT,status TEXT,created_at TEXT)');
            app(TenantExecution::class)->run($store, fn () => User::forceCreate(['id' => 10, 'name' => 'Synthetic inventory counter', 'email' => 'counter@example.test', 'type' => 'inventory', 'inventory_web_role' => 'counter', 'password' => Hash::make('synthetic-only'), 'is_blocked' => false]));
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->sessionRoot) && is_dir($this->sessionRoot)) {
                $path = str_replace('\\', '/', realpath($this->sessionRoot));
                if (! preg_match('~^F:/retail-platform-build-cache/inventory-web-session-tests/[a-f0-9-]{36}$~D', $path) || is_link($path)) {
                    throw new \LogicException('Unsafe session fixture cleanup.');
                }
                File::deleteDirectory($path);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_portal_login_preserves_local_role_and_uses_per_shop_cookie_path(): void
    {
        $this->get('/s/store-a/inventory/assets/portal.css')->assertOk()->assertHeader('Content-Type','text/css; charset=UTF-8');
        $this->get('/s/store-a/inventory/assets/private.env')->assertNotFound();
        $this->get('/s/store-a/inventory/login')->assertOk()->assertHeader('X-Store-ID', $this->stores['a']->id);
        $result = $this->postJson('/s/store-a/inventory/login', ['email' => 'counter@example.test', 'password' => 'synthetic-only'])->assertOk()->assertJsonPath('redirect', url('/s/store-a/inventory'));
        $cookie = collect($result->headers->getCookies())->first(fn ($cookie) => str_starts_with($cookie->getName(), 'rp_inventory_'));
        $this->assertNotNull($cookie);
        $this->assertSame('/s/store-a/inventory', $cookie->getPath());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertSame(1, (int) $this->anchors['a']->query("SELECT COUNT(*) FROM users WHERE type='inventory' AND inventory_web_role='counter'")->fetchColumn());
        $this->assertSame(0, DB::connection('platform')->table('store_memberships')->where('tenant_user_id', 10)->count());
        $this->withCredentials();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        $this->getJson('/s/store-a/inventory/sessions')->assertOk()->assertJsonPath('sessions', []);
        $this->anchors['a']->exec("INSERT INTO inventory_count_sessions VALUES(1,'Synthetic count','open','2026-12-02')");
        $this->getJson('/s/store-a/inventory/products?session_id=1')->assertOk()->assertJsonStructure(['products']);
        $this->postJson('/s/store-a/inventory/sessions', ['name' => 'Forbidden admin action'])->assertForbidden();
        $this->get('/inventory/login')->assertStatus(503);
        $this->flushHeaders();
        $this->getJson('/s/store-b/inventory/sessions', ['Cookie' => $cookie->getName().'='.$cookie->getValue()])->assertUnauthorized();
    }

    public function test_counter_cannot_manage_sessions_or_access_platform_admin_from_portal_identity(): void
    {
        // A guarded local session identity is sufficient; no central account is minted.
        app(TenantExecution::class)->run($this->stores['a'], function () {
            $user = User::findOrFail(10);
            $this->withSession(['login_inventory_web_'.sha1(SessionGuard::class) => 10]);
        });
        $this->postJson('/s/store-a/inventory/sessions', ['name' => 'Forbidden session'])->assertStatus(401);
        $this->postJson('/api/me', [], ['Authorization' => 'Bearer 10|legacy-inventory'])->assertUnauthorized();
    }

    public function test_web_requests_do_not_use_console_operation_privileges(): void
    {
        $console = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $console->setValue($this->app, false);
        try {
            $this->assertFalse($this->app->runningInConsole());
            try {
                app(TenantExecution::class)->run($this->stores['a'], fn () => null);
                $this->fail('Unprivileged HTTP must not activate a console operation.');
            } catch (\LogicException $expected) {
                $this->assertSame('An isolated console operation is required.', $expected->getMessage());
            }
            $this->get('/s/store-a/inventory/login')->assertOk()->assertHeader('X-Store-ID', $this->stores['a']->id);
            $this->get('/s/store-a/inventory/assets/portal.css')->assertOk();
            $this->get('/s/store-a/debt-statement/'.Str::uuid())->assertNotFound();
            $this->assertFalse(app(\App\Tenancy\TenantContext::class)->active());
        } finally {
            $console->setValue($this->app, true);
        }
    }
}
