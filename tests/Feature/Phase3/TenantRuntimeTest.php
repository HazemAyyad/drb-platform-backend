<?php

namespace Tests\Feature\Phase3;

use App\Models\Platform\Organization;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\Subscription;
use App\Models\Product;
use App\Models\User;
use App\Tenancy\StoreTokenIssuer;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class TenantRuntimeTest extends TestCase
{
    protected array $stores = [];

    protected array $memberships = [];

    protected array $tokens = [];

    protected array $paths = [];

    protected array $queries = [];

    protected PlatformUser $owner;

    protected bool $mysql = false;

    protected array $profiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.mode', 'legacy');
        config()->set('database.default', 'mysql');
        config()->set('database.connections.mysql.database', 'tenant_default_must_not_open');
        $profileFile = getenv('PHASE3_MYSQL_CONFIG');
        if ($profileFile) {
            $this->profiles = json_decode(file_get_contents($profileFile), true, flags: JSON_THROW_ON_ERROR);
            foreach (['central', 'a', 'b'] as $key) {
                $profile = $this->profiles[$key] ?? [];
                if (($profile['driver'] ?? null) !== 'mysql'
                    || ! in_array($profile['host'] ?? null, ['127.0.0.1', 'localhost'], true)
                    || ! preg_match('/^retail_platform_phase3_test_'.$key.'_[a-z0-9_]+$/D', $profile['database'] ?? '')
                    || in_array($profile['username'] ?? '', ['', 'root'], true)) {
                    throw new RuntimeException('Explicit restricted disposable database profiles are required.');
                }
            }
            $this->mysql = true;
        }
        config()->set('database.connections.platform', $this->mysql ? $this->profiles['central'] :
            ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        config()->set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        DB::purge('platform');
        $this->assertSame(0, Artisan::call('platform:migrate', ['--force' => true]));
        if ($this->mysql) {
            $this->assertSame(0, Store::count(), 'Use a new disposable central schema.');
            DB::connection('platform')->beginTransaction();
        }
        $organization = Organization::create(['name' => 'Disposable organization', 'status' => 'active']);
        $this->owner = PlatformUser::create(['name' => 'Disposable owner', 'email' => 'owner@example.test',
            'password' => 'disposable-password', 'status' => 'active', 'is_super_admin' => false]);
        $plan = Plan::create(['name' => 'Test plan', 'code' => 'test', 'price_minor' => 0,
            'currency' => 'ILS', 'billing_interval' => 'month', 'is_active' => true]);
        foreach (['a', 'b'] as $key) {
            if ($this->mysql) {
                $profile = $this->profiles[$key];
                $path = $profile['database'];
            } else {
                $path = base_path('.phase3/fixture-'.Str::uuid().'-'.$key.'.sqlite');
                touch($path);
                $this->paths[] = $path;
                $profile = ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true, 'password' => 'not-for-logs-'.$key];
            }
            config()->set('database.connections.fixture_'.$key, $profile);
            $this->buildTenant('fixture_'.$key, $key);
            $store = new Store($this->storeData($organization, $key));
            $store->forceFill(['status' => 'active', 'database_name' => $path,
                'connection_config' => $profile])->save();
            Subscription::create(['store_id' => $store->id, 'plan_id' => $plan->id, 'status' => 'active',
                'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addDay()->toDateString()]);
            $membership = StoreMembership::create(['platform_user_id' => $this->owner->id, 'store_id' => $store->id,
                'tenant_user_id' => 1, 'role' => 'owner', 'status' => 'active']);
            $this->stores[$key] = $store;
            $this->memberships[$key] = $membership;
            $this->tokens[$key] = app(StoreTokenIssuer::class)->issue($this->owner, $membership);
        }
        $this->registerIsolationRoutes();
        DB::listen(function (QueryExecuted $query): void {
            $this->queries[] = ['connection' => $query->connectionName, 'sql' => $query->sql];
        });
        config()->set('platform.mode', 'platform');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.18']);
    }

    private function storeData(Organization $organization, string $key): array
    {
        return ['organization_id' => $organization->id, 'name' => 'Store '.$key, 'slug' => 'store-'.$key,
            'business_type' => 'retail', 'timezone' => 'Asia/Hebron', 'currency' => 'ILS'];
    }

    protected function buildTenant(string $connection, string $key): void
    {
        $schema = Schema::connection($connection);
        if (! $schema->hasTable('users')) {
            $schema->create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->string('type');
                $table->boolean('is_blocked')->default(false);
                $table->json('admin_sections')->nullable();
                $table->string('phone')->nullable();
                $table->string('sub_phone')->nullable();
                $table->string('city')->nullable();
                $table->text('address')->nullable();
                $table->string('fcm_token')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
            $schema->create('products', function (Blueprint $table): void {
                $table->id();
                $table->string('nameAr');
                $table->integer('stock')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
            $schema->create('app_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('key')->unique();
                $table->text('value')->nullable();
                $table->timestamps();
            });
            $schema->create('attendance_overtime_rules', function (Blueprint $table): void {
                $table->id();
                $table->date('effective_from');
                $table->unsignedInteger('grace_minutes')->default(0);
                $table->timestamps();
            });
            $schema->create('employee_details', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->boolean('is_suspended')->default(false);
                $table->timestamps();
                $table->softDeletes();
            });
            $schema->create('permissions', function (Blueprint $table): void {
                $table->id();
                $table->string('name_en');
            });
            $schema->create('employee_permissions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('employee_id');
                $table->unsignedBigInteger('permission_id');
            });
            if ($key === 'b') {
                $original = DB::getDefaultConnection();
                DB::setDefaultConnection($connection);
                try {
                    (require database_path('migrations/2026_09_02_000002_create_security_center_tables.php'))->up();
                } finally {
                    DB::setDefaultConnection($original);
                }
            }
        }
        if ($this->mysql) {
            // HTTP opens a distinct restricted PDO; seed committed fixtures so
            // it can see them. Reset only these validated disposable schemas.
            foreach ($schema->getTableListing(null, false) as $table) {
                DB::connection($connection)->table($table)->delete();
            }
        }
        DB::connection($connection)->table('users')->insert([
            ['id' => 1, 'name' => 'Owner '.$key, 'email' => 'owner-'.$key.'@example.test', 'password' => Hash::make('test-password'), 'type' => 'admin'],
            ['id' => 2, 'name' => 'Employee '.$key, 'email' => 'employee-'.$key.'@example.test', 'password' => Hash::make('test-password'), 'type' => 'employee'],
        ]);
        DB::connection($connection)->table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
        DB::connection($connection)->table('permissions')->insert(['id' => 1, 'name_en' => 'Stock']);
        if ($key === 'a') {
            DB::connection($connection)->table('employee_permissions')->insert(['employee_id' => 1, 'permission_id' => 1]);
        }
        DB::connection($connection)->table('products')->insert(['id' => 1, 'nameAr' => 'Product '.$key, 'stock' => $key === 'a' ? 10 : 20]);
        if ($key === 'b') {
            DB::connection($connection)->table('products')->insert(['id' => 2, 'nameAr' => 'Only in B', 'stock' => 7]);
        }
        DB::connection($connection)->table('app_settings')->insert(['key' => 'employee_task_subtask_bonus_default', 'value' => $key === 'a' ? '11' : '22']);
    }

    private function registerIsolationRoutes(): void
    {
        // Test-only resource controllers exercise the real HTTP boundary and
        // model binding with colliding IDs; production compatibility routes
        // are also checked independently below.
        $paths = ['GET api/isolation/products/1', 'GET api/isolation/products/2', 'PATCH api/isolation/products/1',
            'PATCH api/isolation/products/2', 'GET api/isolation/cache', 'GET api/isolation/throw',
            'GET api/isolation/capture', 'GET api/isolation/stale', 'GET api/isolation/protected', 'GET api/isolation/flush'];
        config()->set('platform.tenant_routes', array_merge(config('platform.tenant_routes'), $paths));
        Route::middleware(['tenant-api', 'auth:sanctum'])->group(function (): void {
            Route::get('api/isolation/products/{product}', fn (Product $product) => response()->json(['id' => $product->id, 'name' => $product->nameAr, 'stock' => $product->stock]));
            Route::patch('api/isolation/products/{product}', function (Request $request, Product $product) {
                abort_unless($request->user()->type === 'admin', 403);
                $data = $request->validate(['name' => 'required|string|max:100']);
                DB::table('products')->where('id', $product->id)->update(['nameAr' => $data['name']]);

                return response()->json(['status' => 'success']);
            });
            $heldRepository = Cache::store('array');
            Route::get('api/isolation/cache', function (Request $request) use ($heldRepository) {
                if ($request->has('value')) {
                    $heldRepository->put('shared-key', $request->input('value'), 600);
                }
                Log::info('isolation.cache');

                return response()->json(['value' => $heldRepository->get('shared-key'), 'context' => Log::sharedContext(), 'locale' => app()->getLocale()]);
            });
            Route::get('api/isolation/throw', function () {
                throw new RuntimeException('sensitive-database-password');
            });
            Route::get('api/isolation/capture', function () {
                app()->instance('test.stale-product', Product::findOrFail(1));
                app()->instance('test.stale-connection', DB::connection());

                return response()->json(['captured' => true]);
            });
            Route::get('api/isolation/stale', function () {
                app('test.stale-product')->refresh();

                return response()->json(['unsafe' => true]);
            });
            Route::get('api/isolation/protected', fn () => response()->json(['status' => 'success']))->middleware('check.permission:Stock');
            Route::get('api/isolation/flush', function () {
                Cache::flush();

                return response()->json(['unsafe' => true]);
            });
        });
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    protected function inspectTenant(string $key, callable $callback): mixed
    {
        $mode = config('platform.mode');
        config()->set('platform.mode', 'legacy');
        try {
            return $callback(DB::connection('fixture_'.$key));
        } finally {
            config()->set('platform.mode', $mode);
        }
    }

    protected function tearDown(): void
    {
        config()->set('platform.mode', 'legacy');
        foreach (['platform', 'fixture_a', 'fixture_b'] as $connection) {
            while (DB::connection($connection)->transactionLevel() > 0) {
                DB::connection($connection)->rollBack();
            }
        }
        DB::purge('platform');
        foreach (['a', 'b'] as $key) {
            DB::purge('fixture_'.$key);
        }
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    private function assertClean(): void
    {
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('web', Auth::getDefaultDriver());
        $this->assertNull(Auth::guard('sanctum')->user());
        $this->assertArrayNotHasKey('store_uuid', Log::sharedContext());
        foreach ($this->stores as $store) {
            $name = 'tenant_'.str_replace('-', '', $store->id);
            $this->assertArrayNotHasKey($name, DB::getConnections());
            $this->assertNull(config('database.connections.'.$name));
        }
    }

    public function test_colliding_product_and_user_ids_are_isolated_for_reads_and_writes(): void
    {
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/products/1')->assertOk()->assertJsonPath('name', 'Product a');
        $this->assertClean();
        $this->withToken($this->tokens['b'])->getJson('/api/isolation/products/1')->assertOk()->assertJsonPath('name', 'Product b');
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/products/2')->assertNotFound();
        $this->withToken($this->tokens['a'])->patchJson('/api/isolation/products/2', ['name' => 'Stolen'])->assertNotFound();
        $this->withToken($this->tokens['a'])->patchJson('/api/isolation/products/1', ['name' => 'Changed A'])->assertOk();
        $this->withToken($this->tokens['b'])->getJson('/api/isolation/products/1')->assertJsonPath('name', 'Product b');
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/products/1')->assertJsonPath('name', 'Changed A');
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertOk()->assertJsonPath('user.name', 'Owner a');
        $this->withToken($this->tokens['b'])->postJson('/api/me')->assertOk()->assertJsonPath('user.name', 'Owner b');
        $this->assertClean();
    }

    public function test_existing_profile_update_uses_the_bound_local_user_instead_of_supplied_ids(): void
    {
        $this->withToken($this->tokens['a'])->postJson('/api/update/profile', ['id' => 2, 'user_id' => 2, 'name' => 'Updated A', 'email' => 'updated-a@example.test'])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertJsonPath('user.name', 'Updated A');
        $this->withToken($this->tokens['b'])->postJson('/api/me')->assertJsonPath('user.name', 'Owner b');
        $this->assertSame('Employee a', $this->inspectTenant('a', fn ($db) => $db->table('users')->where('id', 2)->value('name')));
        $this->assertClean();
    }

    public function test_headers_query_body_and_database_selectors_cannot_switch_stores(): void
    {
        foreach (['X-Store-ID', 'X-Store-UUID', 'X-Tenant-ID'] as $header) {
            $this->withToken($this->tokens['a'])->withHeader($header, $this->stores['b']->id)->postJson('/api/me')
                ->assertForbidden()->assertJsonPath('code', 'store_selector_mismatch');
            $this->withoutHeader($header);
        }
        foreach (['store_id', 'store_uuid', 'tenant_id', 'organization_id'] as $key) {
            $this->withToken($this->tokens['a'])->postJson('/api/me', [$key => (string) Str::uuid()])->assertForbidden();
        }
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/products/1?store_id='.$this->stores['b']->id)->assertForbidden();
        foreach (['database', 'database_name', 'db_database', 'db_connection', 'connection', 'connection_config'] as $key) {
            $this->withToken($this->tokens['a'])->postJson('/api/me', [$key => $this->stores['b']->database_name])->assertForbidden();
        }
        $this->assertSame([], array_values(array_filter($this->queries, fn ($query) => str_starts_with($query['connection'], 'tenant_'))));
        $this->assertClean();
    }

    public function test_expired_forged_deleted_and_legacy_tokens_are_rejected_before_tenant_queries(): void
    {
        $this->postJson('/api/me')->assertUnauthorized();
        $this->withToken('1|legacy-sanctum-token')->postJson('/api/me')->assertUnauthorized();
        $forged = substr($this->tokens['a'], 0, -1).(str_ends_with($this->tokens['a'], 'a') ? 'b' : 'a');
        $this->withToken($forged)->postJson('/api/me')->assertUnauthorized();
        StoreAccessToken::where('membership_id', $this->memberships['a']->id)->update(['expires_at' => now()->subSecond()]);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertUnauthorized();
        StoreAccessToken::where('membership_id', $this->memberships['b']->id)->delete();
        $this->withToken($this->tokens['b'])->postJson('/api/me')->assertUnauthorized();
        $this->assertSame([], array_values(array_filter($this->queries, fn ($query) => str_starts_with($query['connection'], 'tenant_'))));
        $this->assertClean();
    }

    public function test_revocation_and_role_or_projection_changes_invalidate_old_tokens(): void
    {
        $this->memberships['a']->update(['status' => 'suspended']);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertUnauthorized();
        $this->memberships['a']->update(['status' => 'active']);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertUnauthorized();
        $token = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->withToken($token)->postJson('/api/me')->assertOk();
        $this->memberships['a']->update(['tenant_user_id' => 2, 'role' => 'employee']);
        $this->withToken($token)->postJson('/api/me')->assertUnauthorized();
        $this->memberships['b']->delete();
        $this->withToken($this->tokens['b'])->postJson('/api/me')->assertUnauthorized();
        $this->assertClean();
    }

    public function test_subscription_dates_store_and_platform_user_states_fail_closed(): void
    {
        $subscription = Subscription::where('store_id', $this->stores['a']->id)->firstOrFail();
        foreach (['suspended', 'expired', 'cancelled'] as $status) {
            $subscription->update(['status' => $status]);
            $this->withToken($this->tokens['a'])->postJson('/api/me')->assertForbidden();
        }
        $subscription->update(['status' => 'active', 'ends_at' => now()->subDay()->toDateString()]);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertForbidden();
        $subscription->update(['starts_at' => now()->addDay()->toDateString(), 'ends_at' => null]);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertForbidden();
        $subscription->update(['starts_at' => now()->subDay()->toDateString()]);
        $this->stores['a']->forceFill(['status' => 'draft'])->save();
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertForbidden();
        $this->stores['a']->forceFill(['status' => 'active'])->save();
        $this->owner->update(['status' => 'suspended']);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertForbidden();
        $this->assertClean();
    }

    public function test_super_admin_cannot_use_a_permanent_membership_as_support_access(): void
    {
        $this->owner->update(['is_super_admin' => true]);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertForbidden();
        $this->expectException(TenantAccessDenied::class);
        app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
    }

    public function test_cached_settings_and_a_held_cache_repository_are_scoped_at_use_time(): void
    {
        $this->withToken($this->tokens['a'])->getJson('/api/app/settings')->assertOk()->assertJsonPath('settings.employee_task_subtask_bonus_default', 11);
        $this->withToken($this->tokens['b'])->getJson('/api/app/settings')->assertOk()->assertJsonPath('settings.employee_task_subtask_bonus_default', 22);
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/cache?value=alpha')->assertJsonPath('value', 'alpha');
        $this->withToken($this->tokens['b'])->getJson('/api/isolation/cache')->assertJsonPath('value', null);
        $this->withToken($this->tokens['b'])->getJson('/api/isolation/cache?value=beta')->assertJsonPath('value', 'beta');
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/cache')->assertJsonPath('value', 'alpha')->assertJsonPath('context.store_uuid', $this->stores['a']->id);
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/flush')->assertStatus(500);
        $this->withToken($this->tokens['b'])->getJson('/api/isolation/cache')->assertJsonPath('value', 'beta');
        $this->assertClean();
    }

    public function test_rate_limits_are_independent_when_local_user_ids_and_ip_are_identical(): void
    {
        config()->set('platform.tenant_rate_limit', 2);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertOk();
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertOk();
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertStatus(429)->assertJsonPath('code', 'tenant_rate_limited');
        $this->withToken($this->tokens['b'])->postJson('/api/me')->assertOk()->assertJsonPath('user.name', 'Owner b');
        $this->assertClean();
    }

    public function test_failed_requests_and_stale_models_cannot_reuse_a_previous_store_connection(): void
    {
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/throw')->assertStatus(500)->assertDontSee('sensitive-database-password');
        $this->assertClean();
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/capture')->assertOk();
        $this->withToken($this->tokens['b'])->getJson('/api/isolation/stale')->assertStatus(500);
        $this->assertClean();
        $this->withToken($this->tokens['b'])->postJson('/api/me')->assertJsonPath('user.name', 'Owner b');
        $this->expectException(LogicException::class);
        app('test.stale-connection')->select('SELECT 1');
    }

    public function test_missing_profiles_and_inactive_or_missing_local_users_never_fall_back(): void
    {
        $profile = $this->stores['a']->connection_config;
        $this->stores['a']->forceFill(['connection_config' => null])->save();
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertStatus(503)->assertJsonPath('code', 'tenant_database_unavailable');
        $this->stores['a']->forceFill(['connection_config' => $profile])->save();
        $this->inspectTenant('a', fn ($db) => $db->table('users')->where('id', 1)->update(['is_blocked' => true]));
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertForbidden()->assertJsonPath('code', 'tenant_user_unavailable');
        $this->inspectTenant('a', fn ($db) => $db->table('users')->where('id', 1)->delete());
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertForbidden();
        $this->assertClean();
    }

    public function test_credentials_and_token_secrets_are_not_stored_in_plaintext_or_serialized(): void
    {
        $raw = DB::connection('platform')->table('stores')->where('id', $this->stores['a']->id)->value('connection_config');
        $this->assertStringNotContainsString('not-for-logs-a', $raw);
        $this->assertStringNotContainsString($this->stores['a']->database_name, $raw);
        $this->assertArrayNotHasKey('connection_config', $this->stores['a']->toArray());
        [, $secret] = explode('.', $this->tokens['a'], 2);
        $row = DB::connection('platform')->table('platform_personal_access_tokens')->where('store_id', $this->stores['a']->id)->first();
        $this->assertSame(hash('sha256', $secret), $row->token_hash);
        $this->assertStringNotContainsString($secret, json_encode($row));
    }

    public function test_direct_legacy_connections_and_unqualified_models_require_a_context(): void
    {
        foreach ([fn () => DB::connection('mysql'), fn () => DB::connection('fixture_a'), fn () => User::query()->count(), fn () => DB::build(['driver' => 'sqlite', 'database' => ':memory:'])] as $operation) {
            try {
                $operation();
                $this->fail('Unscoped operational access was allowed.');
            } catch (LogicException $error) {
                $this->assertNotEmpty($error->getMessage());
            }
        }
        $this->assertClean();
    }

    public function test_unsupported_routes_and_uploads_remain_closed(): void
    {
        $this->withToken($this->tokens['a'])->postJson('/api/login')->assertStatus(503);
        $this->withToken($this->tokens['a'])->getJson('/api/all/products')->assertStatus(503);
        $this->withToken($this->tokens['a'])->postJson('/Users/Register')->assertStatus(503);
        $file = UploadedFile::fake()->create('attachment.txt', 1);
        $this->withToken($this->tokens['a'])->post('/api/update/profile', ['employee_img' => $file])->assertStatus(503);
        $this->assertClean();
    }

    public function test_local_employee_permissions_remain_tenant_local(): void
    {
        $employee = PlatformUser::create(['name' => 'Employee', 'email' => 'staff@example.test', 'password' => 'disposable-password', 'status' => 'active']);
        $tokens = [];
        foreach (['a', 'b'] as $key) {
            $membership = StoreMembership::create(['platform_user_id' => $employee->id, 'store_id' => $this->stores[$key]->id,
                'tenant_user_id' => 2, 'role' => 'employee', 'status' => 'active']);
            $tokens[$key] = app(StoreTokenIssuer::class)->issue($employee, $membership);
        }
        $this->withToken($tokens['a'])->getJson('/api/isolation/protected')->assertOk()->assertJsonPath('status', 'success');
        $this->withToken($tokens['b'])->getJson('/api/isolation/protected')->assertOk()->assertJsonPath('status', 'error');
        $this->withToken($tokens['a'])->patchJson('/api/isolation/products/1', ['name' => 'Not an admin'])->assertForbidden();
        $this->assertClean();
    }

    public function test_locks_and_cache_bulk_operations_do_not_collide_between_stores(): void
    {
        config()->set('platform.tenant_routes', array_merge(config('platform.tenant_routes'), ['GET api/isolation/lock']));
        Route::middleware('tenant-api')->get('api/isolation/lock', function (Request $request) {
            if ($request->boolean('stale')) {
                app('test.held-lock')->release();
            }
            $lock = Cache::store('array')->lock('same-lock', 60);
            $acquired = $lock->get();
            if ($request->boolean('hold')) {
                app()->instance('test.held-lock', $lock);
            }
            Cache::putMany(['counter' => 3, 'second' => 'value'], 60);
            Cache::increment('counter', 2);
            Cache::decrement('counter');
            Cache::touch('counter', 100);

            return response()->json(['acquired' => $acquired, 'many' => Cache::many(['counter', 'second']), 'prefix' => Cache::getStore()->getPrefix()]);
        });
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/lock?hold=1')->assertJsonPath('acquired', true)->assertJsonPath('many.counter', 4);
        $this->withToken($this->tokens['b'])->getJson('/api/isolation/lock')->assertJsonPath('acquired', true)->assertJsonPath('many.counter', 4);
        $this->withToken($this->tokens['b'])->getJson('/api/isolation/lock?stale=1')->assertStatus(500);
        $this->assertClean();
    }

    public function test_security_table_readiness_and_ip_blocks_are_not_shared_between_tenants(): void
    {
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertOk();
        $this->inspectTenant('b', fn ($db) => $db->table('security_ip_blocks')->insert([
            'ip_address' => '198.51.100.18', 'active' => true, 'blocked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->withToken($this->tokens['b'])->postJson('/api/me')->assertForbidden()->assertJsonPath('code', 'ip_blocked');
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertOk();
        $this->assertClean();
    }

    public function test_issuance_cannot_target_another_users_membership_and_nonce_changes_do_not_reuse_versions(): void
    {
        $other = PlatformUser::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'disposable-password', 'status' => 'active']);
        try {
            app(StoreTokenIssuer::class)->issue($other, $this->memberships['a']);
            $this->fail('Cross-user token issuance succeeded.');
        } catch (TenantAccessDenied $error) {
            $this->assertSame(403, $error->getResponse()->getStatusCode());
        }
        $version = $this->memberships['a']->fresh()->auth_version;
        $this->memberships['a']->update(['role' => 'manager']);
        $this->assertNotSame($version, $this->memberships['a']->fresh()->auth_version);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertUnauthorized();
    }

    public function test_tenant_guard_does_not_accept_a_session_without_a_store_token(): void
    {
        $local = new User;
        $local->forceFill(['id' => 1, 'type' => 'admin']);
        $this->actingAs($local, 'web');
        $this->postJson('/api/me')->assertUnauthorized();
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_connection_failure_and_corrupt_credentials_never_fall_back_or_expose_secrets(): void
    {
        DB::connection('platform')->table('stores')->where('id', $this->stores['a']->id)->update(['connection_config' => 'corrupt-ciphertext']);
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertStatus(503)->assertJsonPath('code', 'tenant_database_unavailable');
        $this->stores['a']->forceFill(['database_name' => 'unavailable_disposable_tenant', 'connection_config' => [
            'driver' => 'mysql', 'database' => 'unavailable_disposable_tenant', 'host' => '127.0.0.1',
            'port' => 1, 'username' => 'unavailable', 'password' => 'do-not-log-connection-secret',
        ]])->save();
        $this->withToken($this->tokens['a'])->postJson('/api/me')->assertStatus(503)
            ->assertJsonPath('code', 'tenant_database_unavailable')->assertDontSee('do-not-log-connection-secret');
        $this->assertClean();
        $this->withToken($this->tokens['b'])->postJson('/api/me')->assertOk()->assertJsonPath('user.name', 'Owner b');
    }

    public function test_request_ids_logs_and_locale_are_reset_between_successive_requests(): void
    {
        $locale = app()->getLocale();
        $other = $locale === 'en' ? 'ar' : 'en';
        $a = $this->withToken($this->tokens['a'])->withHeader('lang', $other)->getJson('/api/isolation/cache');
        $a->assertJsonPath('locale', $other)->assertJsonPath('context.store_uuid', $this->stores['a']->id);
        $this->withoutHeader('lang');
        $b = $this->withToken($this->tokens['b'])->getJson('/api/isolation/cache');
        $b->assertJsonPath('locale', $locale)->assertJsonPath('context.store_uuid', $this->stores['b']->id);
        $this->assertTrue(Str::isUuid($a->headers->get('X-Request-ID')));
        $this->assertNotSame($a->headers->get('X-Request-ID'), $b->headers->get('X-Request-ID'));
        $this->assertClean();
    }

    public function test_deferred_cache_and_streams_are_rejected_before_they_can_outlive_the_context(): void
    {
        config()->set('platform.tenant_routes', array_merge(config('platform.tenant_routes'), ['GET api/isolation/deferred', 'GET api/isolation/stream']));
        Route::middleware('tenant-api')->get('api/isolation/deferred', function () {
            Cache::flexible('late-value', [1, 2], fn () => 'late-secret');

            return response()->json(['unsafe' => true]);
        });
        Route::middleware('tenant-api')->get('api/isolation/stream', fn () => response()->stream(function () {
            app()->instance('test.stream-executed', true);
        }));
        $this->withToken($this->tokens['a'])->getJson('/api/isolation/deferred')->assertStatus(500);
        $this->withToken($this->tokens['b'])->getJson('/api/isolation/stream')->assertStatus(503)->assertJsonPath('code', 'tenant_streaming_not_available');
        $this->assertFalse(app()->bound('test.stream-executed'));
        $this->assertClean();
        $this->expectException(LogicException::class);
        Cache::memo();
    }

    public function test_a_store_token_is_not_a_platform_web_administrator_session(): void
    {
        $this->withToken($this->tokens['a'])->get('/platform/dashboard')->assertRedirect('/platform/login');
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertNull(Auth::guard('platform')->user());
    }
}
