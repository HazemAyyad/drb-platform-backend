<?php

declare(strict_types=1);

use App\Models\Platform\Organization;
use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\StoreBranding;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\Subscription;
use App\Models\Platform\TenantDatabaseResource;
use App\Models\Platform\TenantOperationRun;
use App\Models\User;
use App\Tenancy\Operations\TenantDatabaseAllocator;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\Operations\TenantMigrator;
use Database\Seeders\TenantBaselineSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

stagingAssert(isset($claim, $input) && app()->runningInConsole()
    && config('platform.mode') === 'platform' && config('tenant_operations.enabled') === false, 'operator_context_required');
stagingAssert(($input['access']['domain'] ?? null) === STAGING_DOMAIN, 'synthetic_account_scope_mismatch');
$principals = [];
foreach (['admin', 'owner'] as $accountRole) {
    $account = $input['access'][$accountRole] ?? [];
    $email = $accountRole.'@retail-platform.example.invalid';
    stagingAssert(($account['email'] ?? null) === $email && is_string($account['password'] ?? null)
        && strlen($account['password']) >= 24, 'invalid_synthetic_account');
    $user = PlatformUser::firstOrCreate(['email' => $email], ['name' => 'Staging '.$accountRole,
        'password' => $account['password'], 'status' => 'active', 'is_super_admin' => $accountRole === 'admin']);
    stagingAssert($user->status === 'active' && $user->is_super_admin === ($accountRole === 'admin')
        && Hash::check($account['password'], $user->password), 'existing_principal_mismatch');
    $principals[$accountRole] = $user;
}
$owner = $principals['owner'];
$plan = Plan::firstOrCreate(['code' => 'staging-only'], ['name' => 'Isolated synthetic preview',
    'price_minor' => 0, 'currency' => 'ILS', 'billing_interval' => 'month', 'is_active' => true]);
stagingAssert($plan->is_active, 'staging_plan_inactive');
foreach (STAGING_STORES as $role => $details) {
    stagingReport(['step' => 'tenants', 'role' => $role, 'stage' => 'preparing']);
    $organization = Organization::firstOrCreate(['name' => $details['name'].' organization'], ['status' => 'active']);
    stagingAssert($organization->status === 'active', 'organization_inactive');
    $store = Store::find($details['id']);
    $profile = ['driver' => 'mysql'] + $input['profiles'][$role];
    if (! $store) {
        $store = new Store;
        $store->forceFill(['id' => $details['id'], 'organization_id' => $organization->id,
            'name' => $details['name'], 'slug' => $details['slug'], 'status' => 'provisioning',
            'business_type' => 'retail', 'timezone' => 'Asia/Hebron', 'currency' => 'ILS',
            'database_name' => STAGING_DATABASES[$role], 'connection_config' => $profile])->save();
    }
    stagingAssert($store->organization_id === $organization->id && $store->slug === $details['slug']
        && $store->database_name === STAGING_DATABASES[$role] && $store->connection_config === $profile
        && in_array($store->status, ['provisioning', 'active'], true), 'existing_store_mismatch');
    $subscription = Subscription::firstOrCreate(['store_id' => $store->id], ['plan_id' => $plan->id,
        'status' => 'trial', 'starts_at' => now()->toDateString(), 'ends_at' => null]);
    stagingAssert($subscription->plan_id === $plan->id && $subscription->status === 'trial', 'subscription_mismatch');
    $run = TenantOperationRun::firstOrCreate(['store_id' => $store->id, 'kind' => 'provision',
        'idempotency_key' => 'staging-preallocated-'.$claim['databases'][$role]['resource_uuid']],
        ['status' => 'running', 'step' => 'manual_preallocated', 'attempts' => 1,
            'owner_id' => $owner->id, 'details' => ['manual_preallocated' => true], 'started_at' => now()]);
    $resource = TenantDatabaseResource::find($claim['databases'][$role]['resource_uuid']);
    if (! $resource) {
        $resource = new TenantDatabaseResource;
        $resource->forceFill(['id' => $claim['databases'][$role]['resource_uuid'], 'store_id' => $store->id,
            'operation_id' => $run->id, 'database_name' => STAGING_DATABASES[$role],
            'connection_config' => $profile, 'database_created' => true])->save();
    }
    stagingAssert($resource->store_id === $store->id && $resource->operation_id === $run->id
        && $resource->database_name === STAGING_DATABASES[$role] && $resource->connection_config === $profile,
        'existing_resource_mismatch');
    $version = app(TenantExecution::class)->run($store, function ($connection) use ($store, $resource, $owner, $role): array {
        stagingAssert($connection->getDatabaseName() === STAGING_DATABASES[$role], 'tenant_connection_mismatch');
        // assertIdentity only reads this tenant marker; allocate() is NEVER invoked.
        app(TenantDatabaseAllocator::class)->assertIdentity($resource, $connection);
        $version = app(TenantMigrator::class)->migrate();
        stagingReport(['step' => 'tenants', 'role' => $role, 'stage' => 'migrations_complete'] + $version);
        stagingAssert(Artisan::call('db:seed', ['--class' => TenantBaselineSeeder::class, '--force' => true]) === 0,
            'tenant_baseline_failed');
        $local = User::firstOrCreate(['email' => $owner->email], ['name' => $owner->name,
            'password' => Hash::make(bin2hex(random_bytes(32))), 'type' => 'admin', 'is_blocked' => false]);
        stagingAssert($local->type === 'admin' && ! $local->is_blocked, 'invalid_local_owner');
        $member = StoreMembership::firstOrCreate(['store_id' => $store->id, 'platform_user_id' => $owner->id],
            ['tenant_user_id' => $local->id, 'role' => 'owner', 'status' => 'active']);
        stagingAssert($member->role === 'owner' && $member->status === 'active'
            && $member->tenant_user_id === $local->id, 'owner_membership_mismatch');
        OrganizationMembership::firstOrCreate(['organization_id' => $store->organization_id, 'platform_user_id' => $owner->id],
            ['role' => 'owner', 'status' => 'active']);
        app(TenantFiles::class)->namespace($store->id);
        StoreBranding::firstOrCreate(['store_id' => $store->id], ['display_name' => $store->name,
            'customized' => $role === 'altamayoz_preview',
            'primary_color' => $role === 'altamayoz_preview' ? '#006BB3' : '#6B65BD',
            'secondary_color' => $role === 'altamayoz_preview' ? '#061C3F' : '#0F0F31']);
        stagingAssert(DB::table('online_store_settings')->where('id', 1)->exists()
            && DB::table('permissions')->exists() && DB::table('app_settings')->exists(), 'tenant_baseline_incomplete');

        return $version + ['local_owner_id' => $local->id];
    });
    DB::connection('platform')->transaction(function () use ($store, $run, $version): void {
        $store->forceFill(['status' => 'active'])->save();
        $run->update(['status' => 'succeeded', 'step' => 'complete', 'finished_at' => now(),
            'details' => $version + ['manual_preallocated' => true]]);
    });
    stagingReport(['step' => 'tenants', 'role' => $role, 'complete' => true] + $version);
}
