<?php

namespace Tests\Feature\Phase2;

use App\Models\Platform\Organization;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\Subscription;
use App\Models\Platform\SubscriptionEvent;
use App\Models\User;
use App\Services\Platform\PlatformAudit;
use App\Services\Platform\PlatformResources;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PlatformAdminTest extends TestCase
{
    private string $email;

    private string $ip;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.mode', 'platform');
        config()->set('database.default', 'mysql');
        config()->set('database.connections.mysql.database', 'tenant_connection_must_never_open');
        if (! config('app.key')) {
            config()->set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        }
        $views = base_path('.phase2/views-'.getmypid());
        if (! is_dir($views)) {
            mkdir($views, 0700, true);
        }
        config()->set('view.compiled', $views);
        if (getenv('PHASE2_PLATFORM_MYSQL') === 'true') {
            $database = (string) config('database.connections.platform.database');
            if (! preg_match('/^retail_platform_phase2_test_[a-z0-9_]+$/D', $database)
                || getenv('RETAIL_PLATFORM_DISPOSABLE_DB') !== $database
                || ! in_array(config('database.connections.platform.host'), ['127.0.0.1', 'localhost'], true)
                || config('database.connections.platform.driver') !== 'mysql') {
                throw new RuntimeException('Explicit isolated platform test schema required.');
            }
        } else {
            config()->set('database.connections.platform', ['driver' => 'sqlite', 'database' => ':memory:',
                'prefix' => '', 'foreign_key_constraints' => true]);
        }
        DB::purge('platform');
        // The runtime database manager now rejects legacy connections before
        // PDO creation; all completed queries must still be central.
        DB::listen(function (QueryExecuted $event): void {
            $this->assertSame('platform', $event->connectionName);
        });
        $this->assertSame(0, Artisan::call('platform:migrate', ['--force' => true]));
        DB::connection('platform')->beginTransaction();
        $this->email = 'admin-'.Str::uuid().'@example.test';
        $this->ip = '198.51.100.'.random_int(1, 250);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ip]);
    }

    protected function tearDown(): void
    {
        $limiter = new RateLimiter(Cache::store('file'));
        $limiter->clear('platform-login:'.hash('sha256', $this->email.'|'.$this->ip));
        $limiter->clear('platform-login-ip:'.hash('sha256', $this->ip));
        while (DB::connection('platform')->transactionLevel() > 0) {
            DB::connection('platform')->rollBack();
        }
        DB::purge('platform');
        parent::tearDown();
    }

    private function admin(array $changes = []): PlatformUser
    {
        return PlatformUser::create($changes + ['name' => 'Central administrator', 'email' => $this->email,
            'password' => 'central-test-password', 'status' => 'active', 'is_super_admin' => true]);
    }

    private function authenticate(): PlatformUser
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'platform');

        return $admin;
    }

    private function storeData(Organization $organization): array
    {
        return ['organization_id' => $organization->id, 'name' => 'المحل الأول', 'slug' => 'first-store',
            'business_type' => 'retail', 'timezone' => 'Asia/Hebron', 'currency' => 'ILS'];
    }

    private function planData(): array
    {
        return ['name' => 'الخطة الأولى', 'code' => 'first', 'price' => '12.50', 'currency' => 'ILS',
            'billing_interval' => 'month', 'is_active' => '1',
            'features' => [['key' => 'employees', 'value' => '5']]];
    }

    public function test_only_central_tables_are_migrated_and_a_second_migration_is_noop(): void
    {
        $tables = DB::connection('platform')->getSchemaBuilder()->getTableListing(null, false);
        $this->assertCount(35, $tables); // 34 central tables and the migration ledger.
        $this->assertContains('platform_app_updates', $tables);
        $this->assertNotContains('users', $tables);
        $this->assertNotContains('products', $tables);
        $this->assertSame(0, Artisan::call('platform:migrate', ['--force' => true]));
        $this->assertStringContainsString('Nothing to migrate', Artisan::output());
    }

    public function test_platform_login_uses_its_own_identity_and_audits_without_secrets(): void
    {
        $user = $this->admin();
        $this->get('/platform/login')->assertOk()->assertSee('retail-platform');
        $this->post('/platform/login', ['email' => strtoupper($user->email), 'password' => 'central-test-password'])
            ->assertRedirect('/platform/dashboard');
        $this->assertAuthenticatedAs($user, 'platform');
        $this->get('/platform/dashboard')->assertOk()->assertSee('نظرة عامة');
        $this->assertNull(Auth::guard('web')->user());
        $this->post('/platform/logout')->assertRedirect('/platform/login');
        $this->assertGuest('platform');
        $this->assertSame(1, PlatformAuditLog::where('action', 'auth.login')->count());
        $this->assertSame(1, PlatformAuditLog::where('action', 'auth.logout')->count());
        $this->assertStringNotContainsString('central-test-password', PlatformAuditLog::all()->toJson());
    }

    public function test_legacy_login_and_non_super_accounts_cannot_enter_platform(): void
    {
        $legacy = new User;
        $legacy->forceFill(['id' => 1, 'name' => 'Legacy admin', 'type' => 'admin']);
        $this->actingAs($legacy, 'web');
        $this->get('/platform/dashboard')->assertRedirect('/platform/login');
        $nonSuper = $this->admin(['is_super_admin' => false]);
        $this->actingAs($nonSuper, 'platform');
        $this->get('/platform/dashboard')->assertForbidden();
        $this->assertGuest('platform');
        $this->assertFalse(Gate::forUser($nonSuper)->allows('create', Organization::class));
    }

    public function test_suspended_admin_is_rejected_at_login_and_during_an_existing_session(): void
    {
        $user = $this->admin(['status' => 'suspended']);
        $this->post('/platform/login', ['email' => $user->email, 'password' => 'central-test-password'])->assertSessionHasErrors('email');
        $this->assertGuest('platform');
        $user->update(['status' => 'active']);
        $this->actingAs($user, 'platform');
        $user->update(['status' => 'suspended']);
        $this->get('/platform/stores')->assertForbidden();
    }

    public function test_login_is_rate_limited_and_failed_attempts_do_not_log_passwords(): void
    {
        $this->admin();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/platform/login', ['email' => $this->email, 'password' => 'wrong-sensitive-password'])->assertSessionHasErrors('email');
        }
        $this->post('/platform/login', ['email' => $this->email, 'password' => 'central-test-password'])->assertStatus(429);
        $logs = PlatformAuditLog::where('action', 'auth.login_failed')->get();
        $this->assertCount(5, $logs);
        $this->assertStringNotContainsString($this->email, $logs->toJson());
        $this->assertStringNotContainsString('wrong-sensitive-password', $logs->toJson());
    }

    public function test_super_admin_can_manage_all_resources_and_audit_them_without_a_tenant(): void
    {
        $this->authenticate();
        $this->post('/platform/organizations', ['name' => 'المؤسسة الأولى', 'billing_email' => 'billing@example.test', 'status' => 'active'])
            ->assertRedirect('/platform/organizations');
        $organization = Organization::firstOrFail();
        $this->post('/platform/stores', $this->storeData($organization))->assertRedirect('/platform/stores');
        $store = Store::firstOrFail();
        $this->assertSame('draft', $store->status);
        $this->assertNull($store->database_name);
        $this->post('/platform/plans', $this->planData())->assertRedirect('/platform/plans');
        $plan = Plan::firstOrFail();
        $this->assertSame(1250, $plan->price_minor);
        $this->assertSame('5', $plan->features()->firstOrFail()->value);
        $subscription = ['store_id' => $store->id, 'plan_id' => $plan->id, 'status' => 'trial', 'starts_at' => '2026-11-20', 'ends_at' => '2026-12-20'];
        $this->post('/platform/subscriptions', $subscription)->assertRedirect('/platform/subscriptions');
        foreach (PlatformResources::RESOURCES as $resource => [$class]) {
            $record = $class::firstOrFail();
            $this->get('/platform/'.$resource)->assertOk();
            $this->get('/platform/'.$resource.'/create')->assertOk();
            $this->get('/platform/'.$resource.'/'.$record->id.'/edit')->assertOk();
        }
        $this->put('/platform/organizations/'.$organization->id, ['name' => 'مؤسسة محدثة', 'status' => 'inactive'])->assertRedirect();
        $this->put('/platform/stores/'.$store->id, array_replace($this->storeData($organization), ['name' => 'محل محدث']))->assertRedirect();
        $this->put('/platform/plans/'.$plan->id, array_replace($this->planData(), ['price' => '15.25']))->assertRedirect();
        $this->put('/platform/subscriptions/'.Subscription::firstOrFail()->id, array_replace($subscription, ['status' => 'active']))->assertRedirect();
        $this->assertSame(2, SubscriptionEvent::count());
        $this->assertSame(8, PlatformAuditLog::whereIn('action', ['organizations.created', 'organizations.updated', 'stores.created', 'stores.updated', 'plans.created', 'plans.updated', 'subscriptions.created', 'subscriptions.updated'])->count());
        $this->get('/platform/audit-logs')->assertOk()->assertSee('سجل التدقيق');
        $this->assertSame('draft', $store->fresh()->status);
    }

    public function test_draft_store_cannot_be_activated_or_given_database_credentials(): void
    {
        $this->authenticate();
        $organization = Organization::create(['name' => 'Organization', 'status' => 'active']);
        $data = $this->storeData($organization);
        $this->post('/platform/stores', $data + ['status' => 'active'])->assertSessionHasErrors('status');
        $this->post('/platform/stores', $data + ['database_name' => 'doctor_bike'])->assertSessionHasErrors('database_name');
        $this->assertSame(0, Store::count());
        $this->post('/platform/stores', $data)->assertRedirect();
        $this->put('/platform/stores/'.Store::firstOrFail()->id, $data + ['status' => 'active'])->assertSessionHasErrors('status');
        $this->assertSame('draft', Store::firstOrFail()->status);
    }

    public function test_subscription_validation_and_deletion_preserve_referenced_records_and_events(): void
    {
        $this->authenticate();
        $organization = Organization::create(['name' => 'Organization', 'status' => 'active']);
        $store = Store::create($this->storeData($organization));
        $this->post('/platform/plans', $this->planData());
        $plan = Plan::firstOrFail();
        $data = ['store_id' => $store->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => '2026-11-20', 'ends_at' => '2026-12-20'];
        $this->post('/platform/subscriptions', array_replace($data, ['ends_at' => '2026-11-19']))->assertSessionHasErrors('ends_at');
        $this->post('/platform/subscriptions', $data)->assertRedirect();
        $this->post('/platform/subscriptions', $data)->assertSessionHasErrors('store_id');
        $subscription = Subscription::firstOrFail();
        $otherStore = Store::create(array_replace($this->storeData($organization), ['slug' => 'another-store']));
        $this->put('/platform/subscriptions/'.$subscription->id, array_replace($data, ['store_id' => $otherStore->id]))->assertSessionHasErrors('store_id');
        $otherStore->delete();
        foreach (['organizations/'.$organization->id, 'stores/'.$store->id, 'plans/'.$plan->id, 'subscriptions/'.$subscription->id] as $path) {
            $this->delete('/platform/'.$path)->assertSessionHasErrors('record');
        }
        $this->put('/platform/subscriptions/'.$subscription->id, array_replace($data, ['status' => 'cancelled']))->assertRedirect();
        $this->delete('/platform/subscriptions/'.$subscription->id)->assertRedirect();
        $this->assertSame(3, SubscriptionEvent::count());
        $this->assertSame(3, SubscriptionEvent::whereNull('subscription_id')->count());
        $this->delete('/platform/stores/'.$store->id)->assertRedirect();
        $this->delete('/platform/organizations/'.$organization->id)->assertRedirect();
        $this->delete('/platform/plans/'.$plan->id)->assertRedirect();
        $this->assertSame(0, Plan::count());
        $this->assertSame(0, DB::connection('platform')->table('plan_features')->count());
    }

    public function test_features_price_precision_unique_slugs_and_references_are_validated(): void
    {
        $this->authenticate();
        $data = $this->planData();
        $this->post('/platform/plans', array_replace($data, ['price' => '1.234']))->assertSessionHasErrors('price');
        $this->post('/platform/plans', array_replace($data, ['features' => [['key' => 'employees', 'value' => '2'], ['key' => 'employees', 'value' => '3']]]))->assertSessionHasErrors('features.0.key');
        $this->post('/platform/plans', array_replace($data, ['price' => '1.234', 'currency' => 'JOD']))->assertRedirect();
        $this->assertSame(1234, Plan::firstOrFail()->price_minor);
        $organization = Organization::create(['name' => 'Organization', 'status' => 'active']);
        $this->post('/platform/stores', array_replace($this->storeData($organization), ['organization_id' => (string) Str::uuid()]))->assertSessionHasErrors('organization_id');
        $this->post('/platform/stores', $this->storeData($organization))->assertRedirect();
        $this->post('/platform/stores', $this->storeData($organization))->assertSessionHasErrors('slug');
    }

    public function test_unavailable_plan_is_rejected_and_audit_redacts_nested_secrets(): void
    {
        $this->authenticate();
        $organization = Organization::create(['name' => 'Organization', 'status' => 'active']);
        $store = Store::create($this->storeData($organization));
        $this->post('/platform/plans', array_replace($this->planData(), ['is_active' => '0']));
        $this->post('/platform/subscriptions', ['store_id' => $store->id, 'plan_id' => Plan::firstOrFail()->id,
            'status' => 'trial', 'starts_at' => '2026-11-20'])->assertSessionHasErrors('plan_id');
        app(PlatformAudit::class)->record('redaction.test', after: ['nested' => ['password' => 'never-log-this', 'name' => 'safe'], 'database_name' => 'private_db']);
        $log = PlatformAuditLog::where('action', 'redaction.test')->firstOrFail();
        $this->assertSame(['nested' => ['name' => 'safe']], $log->after);
    }

    public function test_shared_or_missing_central_database_is_rejected_before_a_query(): void
    {
        config()->set('database.connections.platform.database', '');
        $this->get('/platform/login')->assertStatus(503);
        config()->set('database.connections.platform.database', config('database.connections.mysql.database'));
        $this->get('/platform/login')->assertStatus(503);
        config()->set('platform.mode', 'legacy');
        $this->get('/platform/login')->assertNotFound();
        config()->set('platform.mode', 'platform');
        $this->postJson('/api/login')->assertStatus(503);
    }

    public function test_protected_forms_use_csrf_and_render_user_content_as_text(): void
    {
        $this->authenticate();
        Organization::create(['name' => '<script>alert(1)</script>', 'status' => 'active']);
        $this->get('/platform/organizations')->assertOk()->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->app['env'] = 'local';
        $this->post('/platform/organizations', ['name' => 'Untrusted', 'status' => 'active'])->assertStatus(419);
    }

    public function test_admin_creation_command_creates_only_a_central_hashed_identity(): void
    {
        $this->artisan('platform:create-admin', ['email' => $this->email])
            ->expectsQuestion('Name', 'New central admin')
            ->expectsQuestion('Password', 'central-test-password')
            ->expectsQuestion('Confirm password', 'central-test-password')->assertSuccessful();
        $user = PlatformUser::where('email', $this->email)->firstOrFail();
        $this->assertTrue($user->canManagePlatform());
        $this->assertTrue(Hash::check('central-test-password', $user->password));
        $this->assertArrayNotHasKey('password', $user->toArray());
    }

    public function test_resource_mutation_rolls_back_if_the_audit_cannot_be_written(): void
    {
        $this->authenticate();
        DB::connection('platform')->beforeExecuting(function (string $sql): void {
            if (str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'platform_audit_logs')) {
                throw new RuntimeException('Simulated audit write failure');
            }
        });
        try {
            app(PlatformResources::class)->save('organizations', ['name' => 'Must roll back', 'status' => 'active'], null);
            $this->fail('A mutation succeeded without an audit record.');
        } catch (RuntimeException $error) {
            $this->assertSame('Simulated audit write failure', $error->getMessage());
        }
        $this->assertSame(0, Organization::count());
    }

    public function test_login_does_not_leave_an_authenticated_session_when_audit_fails(): void
    {
        $user = $this->admin();
        DB::connection('platform')->beforeExecuting(function (string $sql): void {
            if (str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'platform_audit_logs')) {
                throw new RuntimeException('Simulated auth audit failure');
            }
        });
        $this->post('/platform/login', ['email' => $user->email, 'password' => 'central-test-password'])->assertStatus(500);
        $this->assertGuest('platform');
    }

    public function test_drb_updates_are_central_and_public_checks_respect_release_thresholds(): void
    {
        $path = '/platform/app-updates';
        $check = fn ($v, $b, $os = 'ios') => $this->getJson("/api/platform/public/app-update?platform=$os&current_version=$v&current_build=$b");
        $check('1.0.0', 70)->assertOk()->assertJson(['has_update' => false]);
        $this->get($path)->assertRedirect(route('platform.login'));
        $owner = $this->authenticate();
        $this->get($path)->assertOk()->assertSee('Windows');
        $data = ['mode' => 'optional', 'latest_version' => '1.0.1', 'latest_build' => 3,
            'minimum_version' => '', 'minimum_build' => '2', 'url' => 'https://example.org/drb',
            'title' => 'تحديث', 'message' => 'DRB'];
        $save = fn ($changes) => $this->post($path.'/ios', $changes + $data);
        $save([])->assertSessionHasErrors('confirmed');
        $save(['minimum_build' => 4])->assertSessionHasErrors('minimum_build');
        $save(['url' => 'http://example.org'])->assertSessionHasErrors('url');
        $save(['confirmed' => 1])->assertSessionHasNoErrors()->assertRedirect();
        $this->get($path)->assertOk()->assertSee('1.0.1 (3)');
        $check('1.0.0', 70)->assertJson(['has_update' => true, 'force_update' => true]);
        $check('1.0.1', 2)->assertJson(['has_update' => true, 'force_update' => false]);
        $check('1.0.1', 3)->assertJson(['has_update' => false]);
        $check('1.0.2', 1)->assertJson(['has_update' => false]);
        $check('1.0.0', 1, 'android')->assertJson(['has_update' => false]);
        $this->actingAs($owner, "platform");
        $save(['mode' => 'required', 'confirmed' => 1])->assertSessionHasNoErrors();
        Auth::guard('platform')->logout();
        $check('1.0.1', 2)->assertJson(['force_update' => true]);
        $this->actingAs($this->admin(['email' => 'regular@example.test','is_super_admin' => false]), 'platform');
        $save(['mode' => 'off'])->assertForbidden();
    }

    public function test_drb_version_report_tracks_only_authorized_store_installs(): void
    {
        $path = '/platform/app-versions';
        $this->get($path)->assertRedirect(route('platform.login'));
        $owner = $this->authenticate();
        $this->get($path)->assertOk();
        $this->post('/platform/organizations', ['name' => 'DRB', 'status' => 'active'])->assertRedirect();
        $this->post('/platform/stores', $this->storeData(Organization::firstOrFail()))->assertRedirect();
        $store = Store::firstOrFail();
        $auth = app(\App\Services\Platform\CentralIdentity::class)->issue($owner);
        $api = '/api/platform/app-version';
        $payload = ['store_id' => $store->id, 'installation' => (string) Str::uuid(), 'platform' => 'android', 'version' => '1.2.5', 'build' => 5];
        $this->postJson($api, $payload)->assertUnauthorized();
        $this->withToken($auth['token'])->postJson($api, $payload)->assertForbidden();
        $membership = \App\Models\Platform\StoreMembership::create(['platform_user_id' => $owner->id,
            'store_id' => $store->id, 'tenant_user_id' => 1, 'role' => 'owner']);
        \App\Models\Platform\StoreAccessToken::create(['platform_user_id' => $owner->id,
            'store_id' => $store->id, 'membership_id' => $membership->id, 'membership_version' => $membership->auth_version,
            'platform_session_id' => $auth['session']->id, 'token_hash' => hash('sha256', Str::random()), 'expires_at' => now()->addHour()]);
        $this->postJson($api, $payload)->assertOk();
        $this->postJson($api, ['build' => 6] + $payload)->assertOk();
        $this->assertSame(1, DB::connection('platform')->table('platform_app_versions')->count());
        $this->actingAs($owner, 'platform')->get($path)->assertOk()->assertSee('1.2.5 (6)')->assertSee($store->name);
        $this->get($path.'?platform=ios')->assertOk()->assertDontSee('1.2.5');
    }
}
