<?php

namespace Tests\Feature\Phase5;

use App\Models\Platform\Organization;
use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\PlatformSession;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreInvitation;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\Subscription;
use App\Models\Platform\TenantOperationRun;
use App\Models\Platform\SupportAccessSession;
use App\Models\User;
use App\Services\Platform\PlatformApiContext;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Phase3\TenantRuntimeTest;

class PlatformIdentityTest extends TenantRuntimeTest
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        if ((new \ReflectionMethod($this, $this->name()))->getDeclaringClass()->getName() === self::class) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.18.'.random_int(0, 250).'.'.random_int(1, 250)]);
        }
    }

    private function login(?PlatformUser $user = null): string
    {
        $this->withoutHeader('Authorization');
        $response = $this->postJson('/api/platform/auth/login', ['email' => ($user ?? $this->owner)->email, 'password' => 'disposable-password']);
        $response->assertOk();
        $this->assertStringStartsWith('rps_', $response->json('platform_token'));
        $this->assertNull(app(PlatformApiContext::class)->user);
        $this->assertSame('web', Auth::getDefaultDriver());

        return $response->json('platform_token');
    }

    public function test_optional_switch_branding_matches_bootstrap_and_legacy_shape(): void
    {
        $platform = $this->login();
        $path = '/api/platform/stores/'.$this->stores['a']->id;
        $this->withToken($platform)->postJson($path.'/switch')->assertOk()->assertJsonMissingPath('branding');
        $branding = $this->getJson($path.'/bootstrap')->assertOk()->json('branding');
        $this->postJson($path.'/switch', [], ['X-Store-Bootstrap' => '1'])->assertOk()
            ->assertJsonStructure(['store_token', 'branding'])->assertJsonPath('branding', $branding);
    }

    private function select(string $platform, string $key): string
    {
        return $this->withToken($platform)->postJson('/api/platform/stores/'.$this->stores[$key]->id.'/switch')
            ->assertOk()->assertJsonPath('clear_store_state', true)->json('store_token');
    }

    private function admin(bool $write = false): PlatformUser
    {
        $admin = PlatformUser::create(['name' => 'Support admin', 'email' => 'support@example.test',
            'password' => 'disposable-password', 'status' => 'active', 'is_super_admin' => true]);
        if ($write) {
            $admin->forceFill(['can_write_support' => true])->save();
        }

        return $admin;
    }

    private function startSupport(string $platform): array
    {
        return $this->withToken($platform)->postJson('/api/platform/support-access',
            ['store_id' => $this->stores['a']->id, 'reason' => 'Investigate a reported settings problem'])
            ->assertCreated()->assertJsonPath('support.read_only', true)->json();
    }

    public function test_central_login_lists_only_owned_stores_and_bootstraps_without_tenant_queries(): void
    {
        $this->memberships['b']->update(['role' => 'manager']);
        $platform = $this->login();
        $this->queries = [];
        $this->withToken($platform)->getJson('/api/platform/stores')->assertOk()->assertJsonCount(2, 'stores')
            ->assertJsonFragment(['role' => 'owner'])->assertJsonFragment(['role' => 'manager']);
        $this->withToken($platform)->getJson('/api/platform/stores/'.$this->stores['a']->id.'/bootstrap')->assertOk()->assertJsonPath('role', 'owner');
        foreach ($this->queries as $query) {
            $this->assertSame('platform', $query['connection']);
        }
        $this->withToken($platform)->getJson('/api/platform/stores/'.Str::uuid().'/bootstrap')->assertForbidden();
        $this->assertNull(app(PlatformApiContext::class)->user);
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_switch_revokes_previous_store_token_for_this_session_and_cannot_cross_headers(): void
    {
        $platform = $this->login();
        $a = $this->select($platform, 'a');
        $this->withToken($a)->postJson('/api/me')->assertOk()->assertJsonPath('user.name', 'Owner a');
        $b = $this->select($platform, 'b');
        $this->withToken($a)->postJson('/api/me')->assertUnauthorized();
        $this->withToken($b)->postJson('/api/me')->assertOk()->assertJsonPath('user.name', 'Owner b');
        $this->withToken($b)->withHeader('X-Store-ID', $this->stores['a']->id)->postJson('/api/me')->assertForbidden();
        $this->withoutHeader('X-Store-ID');
        $this->withToken($platform)->postJson('/api/me')->assertUnauthorized();
        $this->withToken($b)->getJson('/api/platform/stores')->assertUnauthorized();
    }

    public function test_store_list_keeps_the_latest_entry_for_each_account_and_store(): void
    {
        $staff = PlatformUser::create(['name' => 'Staff', 'email' => 'staff@example.test',
            'password' => 'disposable-password', 'status' => 'active']);
        StoreMembership::create(['platform_user_id' => $staff->id, 'store_id' => $this->stores['a']->id,
            'tenant_user_id' => 2, 'role' => 'employee', 'status' => 'active']);

        $owner = $this->login();
        $this->select($owner, 'a');
        $this->travel(1)->minutes();
        $this->select($owner, 'a');
        $ownerEntry = now()->startOfSecond()->toISOString();
        $this->withToken($owner)->postJson('/api/platform/auth/logout-all')->assertOk();

        $this->travel(2)->minutes();
        $staffToken = $this->login($staff);
        $this->withToken($staffToken)->getJson('/api/platform/stores')->assertOk()
            ->assertJsonPath('stores.0.last_entered_at', null);
        $this->select($staffToken, 'a');
        $this->withToken($staffToken)->getJson('/api/platform/stores')->assertOk()
            ->assertJsonPath('stores.0.last_entered_at', now()->startOfSecond()->toISOString());

        $owner = $this->login();
        $rows = collect($this->withToken($owner)->getJson('/api/platform/stores')->assertOk()->json('stores'))->keyBy('id');
        $this->assertSame($ownerEntry, $rows[$this->stores['a']->id]['last_entered_at']);
        $this->assertNull($rows[$this->stores['b']->id]['last_entered_at']);
    }

    public function test_logout_revokes_device_tokens_but_another_device_stays_valid(): void
    {
        $first = $this->login();
        $a = $this->select($first, 'a');
        $second = $this->login();
        $b = $this->select($second, 'b');
        $this->withToken($first)->postJson('/api/platform/auth/logout')->assertOk();
        $this->withToken($a)->postJson('/api/me')->assertUnauthorized();
        $this->withToken($first)->getJson('/api/platform/me')->assertUnauthorized();
        $this->withToken($b)->postJson('/api/me')->assertOk();
        $this->withToken($second)->postJson('/api/platform/auth/logout-all')->assertOk();
        $this->withToken($b)->postJson('/api/me')->assertUnauthorized();
    }

    public function test_password_change_invalidates_central_and_derived_store_tokens(): void
    {
        $platform = $this->login();
        $store = $this->select($platform, 'a');
        $this->owner->update(['password' => 'a-new-central-password']);
        $this->withToken($platform)->getJson('/api/platform/me')->assertUnauthorized();
        $this->withToken($store)->postJson('/api/me')->assertUnauthorized();
    }

    public function test_subscription_suspension_is_visible_but_prevents_switch_and_old_access(): void
    {
        $platform = $this->login();
        $store = $this->select($platform, 'a');
        $this->stores['a']->subscriptions()->update(['status' => 'suspended']);
        $this->withToken($platform)->getJson('/api/platform/stores')->assertOk()->assertJsonFragment(['id' => $this->stores['a']->id, 'available' => false]);
        $this->withToken($platform)->postJson('/api/platform/stores/'.$this->stores['a']->id.'/switch')->assertForbidden();
        $this->withToken($store)->postJson('/api/me')->assertForbidden();
    }

    public function test_employee_sees_only_their_store_and_cannot_invite_or_manage_members(): void
    {
        $staff = PlatformUser::create(['name' => 'Staff', 'email' => 'staff@example.test', 'password' => 'disposable-password', 'status' => 'active']);
        StoreMembership::create(['platform_user_id' => $staff->id, 'store_id' => $this->stores['a']->id, 'tenant_user_id' => 2, 'role' => 'employee', 'status' => 'active']);
        $platform = $this->login($staff);
        $this->withToken($platform)->getJson('/api/platform/stores')->assertJsonCount(1, 'stores');
        $this->withToken($platform)->postJson('/api/platform/stores/'.$this->stores['b']->id.'/switch')->assertForbidden();
        $this->withToken($platform)->postJson('/api/platform/stores/'.$this->stores['a']->id.'/invitations', ['email' => 'new@example.test', 'role' => 'manager'])->assertForbidden();
        $this->withToken($platform)->getJson('/api/platform/stores/'.$this->stores['a']->id.'/memberships')->assertForbidden();
    }

    public function test_invitation_creates_a_local_projection_once_without_touching_the_other_store(): void
    {
        $platform = $this->login();
        $response = $this->withToken($platform)->postJson('/api/platform/stores/'.$this->stores['a']->id.'/invitations', ['email' => 'new@example.test', 'role' => 'manager'])->assertCreated();
        $id = $response->json('invitation.id');
        $secret = $response->json('invitation_token');
        $this->assertStringNotContainsString($secret, StoreInvitation::all()->toJson());
        $this->assertStringNotContainsString($secret, PlatformAuditLog::all()->toJson());
        $this->withToken($platform)->getJson('/api/platform/stores/'.$this->stores['a']->id.'/invitations')
            ->assertOk()->assertJsonCount(1, 'invitations')->assertDontSee($secret)->assertDontSee('token_hash');
        $this->withoutHeader('Authorization');
        $console = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $previous = $console->getValue($this->app);
        $console->setValue($this->app, false);
        try {
            $this->postJson('/api/platform/invitations/'.$id.'/accept', ['invitation_token' => $secret, 'name' => 'New member',
                'password' => 'disposable-password', 'password_confirmation' => 'disposable-password'])->assertCreated();
        } finally {
            $console->setValue($this->app, $previous);
        }
        $this->assertNull(app(PlatformApiContext::class)->user);
        $this->postJson('/api/platform/invitations/'.$id.'/accept', ['invitation_token' => $secret])->assertStatus(409);
        $user = PlatformUser::where('email', 'new@example.test')->sole();
        $membership = StoreMembership::where('platform_user_id', $user->id)->sole();
        $this->assertSame('manager', $membership->role);
        $this->inspectTenant('a', function ($db) use ($membership): void {
            $this->assertSame('admin', $db->table('users')->where('id', $membership->tenant_user_id)->value('type'));
            $this->assertSame(1, $db->table('users')->where('email', 'new@example.test')->count());
        });
        $this->inspectTenant('b', fn ($db) => $this->assertSame(0, $db->table('users')->where('email', 'new@example.test')->count()));
        $memberPlatform = $this->login($user);
        $storeToken = $this->select($memberPlatform, 'a');
        $this->withToken($storeToken)->postJson('/api/me')->assertOk()->assertJsonPath('user.name', 'New member');
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_existing_account_invitation_requires_its_authenticated_session(): void
    {
        $existing = PlatformUser::create(['name' => 'Existing', 'email' => 'existing@example.test', 'password' => 'disposable-password', 'status' => 'active']);
        $platform = $this->login();
        $invite = $this->withToken($platform)->postJson('/api/platform/stores/'.$this->stores['a']->id.'/invitations', ['email' => $existing->email, 'role' => 'employee'])->assertCreated()->json();
        $data = ['invitation_token' => $invite['invitation_token']];
        $invitePath = '/api/platform/invitations/'.$invite['invitation']['id'];
        $this->getJson('/api/platform/stores')->assertOk()->assertJsonPath('store_invitation_expires_at', null);
        $this->postJson($invitePath.'/check', $data)->assertNotFound();
        $this->withoutHeader('Authorization');
        $this->postJson($invitePath.'/check', $data)->assertOk()->assertJson(['available' => true]);
        $this->postJson($invitePath.'/accept', $data)->assertUnauthorized();
        $memberPlatform = $this->login($existing);
        $this->withToken($memberPlatform)->getJson('/api/platform/stores')->assertOk()
            ->assertJsonPath('store_invitation_expires_at', $invite['invitation']['expires_at']);
        $this->postJson($invitePath.'/accept', $data)->assertCreated();
        $this->postJson($invitePath.'/check', $data)->assertNotFound();
        $this->getJson('/api/platform/stores')->assertOk()->assertJsonPath('store_invitation_expires_at', null);
        $member = StoreMembership::where('platform_user_id', $existing->id)->sole();
        $this->inspectTenant('a', fn ($db) => $this->assertSame(1, $db->table('employee_details')->where('user_id', $member->tenant_user_id)->count()));
        $this->assertTrue(Hash::check('disposable-password', $existing->fresh()->password));
    }

    public function test_expired_revoked_and_forged_invitations_do_not_create_accounts(): void
    {
        $platform = $this->login();
        $invite = $this->withToken($platform)->postJson('/api/platform/stores/'.$this->stores['a']->id.'/invitations', ['email' => 'new@example.test', 'role' => 'employee'])->assertCreated()->json();
        $id = $invite['invitation']['id'];
        $this->withoutHeader('Authorization');
        $this->postJson('/api/platform/invitations/'.$id.'/accept', ['invitation_token' => str_repeat('f', 64)])->assertNotFound();
        StoreInvitation::findOrFail($id)->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/platform/invitations/'.$id.'/accept', ['invitation_token' => $invite['invitation_token']])->assertStatus(409);
        StoreInvitation::findOrFail($id)->update(['expires_at' => now()->addHour()]);
        $this->withToken($platform)->deleteJson('/api/platform/stores/'.$this->stores['a']->id.'/invitations/'.$id)->assertOk();
        $this->withoutHeader('Authorization');
        $this->postJson('/api/platform/invitations/'.$id.'/accept', ['invitation_token' => $invite['invitation_token']])->assertStatus(409);
        $this->assertSame(1, PlatformUser::count());
    }

    public function test_owner_suspends_member_and_old_tokens_stay_revoked_after_reactivation(): void
    {
        $staff = PlatformUser::create(['name' => 'Staff', 'email' => 'staff@example.test', 'password' => 'disposable-password', 'status' => 'active']);
        $member = StoreMembership::create(['platform_user_id' => $staff->id, 'store_id' => $this->stores['a']->id, 'tenant_user_id' => 2, 'role' => 'employee', 'status' => 'active']);
        $staffPlatform = $this->login($staff);
        $token = $this->select($staffPlatform, 'a');
        $owner = $this->login();
        $path = '/api/platform/stores/'.$this->stores['a']->id.'/memberships/'.$member->id;
        $this->withToken($owner)->patchJson($path, ['status' => 'suspended'])->assertOk();
        $this->withToken($token)->postJson('/api/me')->assertUnauthorized();
        $this->withToken($owner)->patchJson($path, ['status' => 'active'])->assertOk();
        $this->withToken($token)->postJson('/api/me')->assertUnauthorized();
        $this->withToken($owner)->patchJson('/api/platform/stores/'.$this->stores['b']->id.'/memberships/'.$member->id, ['status' => 'suspended'])->assertNotFound();
        $this->withToken($owner)->patchJson('/api/platform/stores/'.$this->stores['a']->id.'/memberships/'.$this->memberships['a']->id, ['status' => 'suspended'])->assertForbidden();
    }

    public function test_support_defaults_read_only_has_banner_audit_and_no_permanent_local_user(): void
    {
        $admin = $this->admin();
        $platform = $this->login($admin);
        $data = $this->startSupport($platform);
        $token = $data['store_token'];
        $this->withToken($token)->postJson('/api/me')->assertOk()->assertJsonPath('_support.read_only', true)->assertHeader('X-Support-Session', $data['support']['id']);
        $this->withToken($token)->postJson('/api/update/profile', ['name' => 'Unsafe'])->assertForbidden()->assertJsonPath('code', 'support_read_only');
        $this->inspectTenant('a', fn ($db) => $this->assertSame(2, $db->table('users')->count()));
        $this->assertSame(0, StoreMembership::where('platform_user_id', $admin->id)->count());
        $this->assertSame(2, PlatformAuditLog::where('action', 'support.request')->where('actor_id', $admin->id)->count());
        $this->assertFalse(app(TenantContext::class)->active());
        $this->withToken($platform)->deleteJson('/api/platform/support-access/'.$data['support']['id'])->assertOk();
        $this->withToken($token)->postJson('/api/me')->assertUnauthorized();
    }

    public function test_support_expiry_and_store_binding_cannot_be_bypassed(): void
    {
        $platform = $this->login($this->admin());
        $data = $this->startSupport($platform);
        $this->withToken($data['store_token'])->withHeader('X-Store-ID', $this->stores['b']->id)->postJson('/api/me')->assertForbidden();
        $this->withoutHeader('X-Store-ID');
        SupportAccessSession::findOrFail($data['support']['id'])->update(['expires_at' => now()->subSecond()]);
        $this->withToken($data['store_token'])->postJson('/api/me')->assertUnauthorized();
        $this->assertSame(1, PlatformAuditLog::where('action', 'support.expired')->count());
        $this->withToken($platform)->patchJson('/api/platform/support-access/'.$data['support']['id'], ['confirm_write' => true, 'write_reason' => 'Try to extend expired support'])->assertNotFound();
    }

    public function test_support_write_requires_separate_permission_and_confirmation(): void
    {
        $platform = $this->login($this->admin());
        $data = $this->startSupport($platform);
        $path = '/api/platform/support-access/'.$data['support']['id'];
        $this->withToken($platform)->patchJson($path, ['confirm_write' => true, 'write_reason' => 'Explicit profile repair required'])->assertForbidden();
        $this->withToken($platform)->patchJson($path, ['write_reason' => 'Explicit profile repair required'])->assertStatus(422);
    }

    public function test_authorized_support_write_remains_time_limited_and_audited(): void
    {
        $admin = $this->admin(true);
        $platform = $this->login($admin);
        $data = $this->startSupport($platform);
        $expires = SupportAccessSession::findOrFail($data['support']['id'])->expires_at;
        $this->withToken($platform)->patchJson('/api/platform/support-access/'.$data['support']['id'], ['confirm_write' => true, 'write_reason' => 'Explicit profile repair required'])
            ->assertOk()->assertJsonPath('support.read_only', false);
        $this->withToken($data['store_token'])->postJson('/api/update/profile', ['name' => 'Repaired by support', 'email' => 'owner-a@example.test'])
            ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('_support.read_only', false);
        $this->inspectTenant('a', fn ($db) => $this->assertSame('Repaired by support', $db->table('users')->where('id', 1)->value('name')));
        $this->inspectTenant('b', fn ($db) => $this->assertSame('Owner b', $db->table('users')->where('id', 1)->value('name')));
        $this->assertTrue($expires->equalTo(SupportAccessSession::findOrFail($data['support']['id'])->expires_at));
        $this->assertSame(1, PlatformAuditLog::where('action', 'support.write_enabled')->where('actor_id', $admin->id)->count());
        $this->withToken($platform)->postJson('/api/platform/auth/logout')->assertOk();
        $this->withToken($data['store_token'])->postJson('/api/me')->assertUnauthorized();
    }

    public function test_non_admin_cannot_open_support_and_admin_cannot_use_normal_store_membership(): void
    {
        $platform = $this->login();
        $this->withToken($platform)->postJson('/api/platform/support-access', ['store_id' => $this->stores['a']->id, 'reason' => 'Attempt unauthorized support'])->assertForbidden();
        $admin = $this->admin();
        $platform = $this->login($admin);
        $this->withToken($platform)->postJson('/api/platform/stores/'.$this->stores['a']->id.'/switch')->assertForbidden();
        $this->withToken($platform)->get('/platform/dashboard')->assertRedirect('/platform/login');
    }

    public function test_login_rate_limits_and_expired_central_sessions_fail_closed(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/platform/auth/login', ['email' => 'absent@example.test', 'password' => 'wrong-password'])->assertUnauthorized();
        }
        $this->postJson('/api/platform/auth/login', ['email' => 'absent@example.test', 'password' => 'wrong-password'])->assertStatus(429);
        $platform = $this->login();
        PlatformSession::query()->update(['expires_at' => now()->subMinute()]);
        $this->withToken($platform)->getJson('/api/platform/me')->assertUnauthorized();
        $this->withoutHeader('Authorization');
        $this->getJson('/api/platform/me')->assertUnauthorized();
    }

    public function test_invitation_acceptance_resumes_after_projection_commit_without_duplicate_users(): void
    {
        $platform = $this->login();
        $invite = $this->withToken($platform)->postJson('/api/platform/stores/'.$this->stores['a']->id.'/invitations',
            ['email' => 'resume@example.test', 'role' => 'manager'])->assertCreated()->json();
        $interrupt = true;
        Event::listen('eloquent.creating: '.PlatformAuditLog::class, function ($log) use (&$interrupt): void {
            if ($log->action === 'identity.invitation_accepted' && $interrupt) {
                $interrupt = false;
                throw new \RuntimeException('injected-central-audit-interruption');
            }
        });
        $this->withoutHeader('Authorization');
        $path = '/api/platform/invitations/'.$invite['invitation']['id'].'/accept';
        $this->postJson($path, ['invitation_token' => $invite['invitation_token'], 'name' => 'Resume member',
            'password' => 'disposable-password', 'password_confirmation' => 'disposable-password'])->assertStatus(500);
        $this->assertSame('accepting', StoreInvitation::findOrFail($invite['invitation']['id'])->status);
        $this->assertFalse(app(TenantContext::class)->active());
        $user = PlatformUser::where('email', 'resume@example.test')->sole();
        $memberPlatform = $this->login($user);
        $this->withToken($memberPlatform)->postJson($path, ['invitation_token' => $invite['invitation_token']])->assertCreated();
        $this->inspectTenant('a', fn ($db) => $this->assertSame(1, $db->table('users')->where('email', 'resume@example.test')->count()));
        $this->assertSame(1, StoreMembership::where('platform_user_id', $user->id)->count());
    }

    public function test_failed_support_write_audit_rolls_back_the_permission_change(): void
    {
        $platform = $this->login($this->admin(true));
        $data = $this->startSupport($platform);
        Event::listen('eloquent.creating: '.PlatformAuditLog::class, function ($log): void {
            if ($log->action === 'support.write_enabled') {
                throw new \RuntimeException('audit-storage-unavailable');
            }
        });
        $this->withToken($platform)->patchJson('/api/platform/support-access/'.$data['support']['id'],
            ['confirm_write' => true, 'write_reason' => 'Explicit profile repair required'])->assertStatus(500);
        $this->assertTrue(SupportAccessSession::findOrFail($data['support']['id'])->read_only);
        $this->withToken($data['store_token'])->postJson('/api/update/profile', ['name' => 'Unsafe'])->assertForbidden();
    }

    public function test_operator_commands_link_an_owner_and_guard_support_write_permission(): void
    {
        $password = $this->owner->password;
        $this->artisan('platform:create-owner', ['email' => $this->owner->email, 'organization' => $this->stores['a']->organization_id])->assertSuccessful();
        $this->assertSame($password, $this->owner->fresh()->password);
        $this->assertSame(1, OrganizationMembership::where('platform_user_id', $this->owner->id)->count());
        $admin = $this->admin();
        $central = $this->login($admin);
        $this->artisan('platform:support-write', ['user' => $admin->id])->assertFailed();
        $this->assertFalse($admin->fresh()->can_write_support);
        $this->artisan('platform:support-write', ['user' => $admin->id, '--force' => true])->assertSuccessful();
        $this->assertTrue($admin->fresh()->can_write_support);
        $this->withToken($central)->getJson('/api/platform/me')->assertUnauthorized();
    }

    public function test_tenant_profile_errors_do_not_expose_database_or_exception_details(): void
    {
        Event::listen('eloquent.updating: '.User::class, function (): void {
            throw new \RuntimeException('private-connection-secret');
        });
        $this->withToken($this->tokens['a'])->postJson('/api/update/profile', ['name' => 'Updated', 'email' => 'owner-a@example.test'])
            ->assertStatus(500)->assertJsonPath('code', 'profile_update_failed')->assertDontSee('private-connection-secret');
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_owner_registration_creates_an_organization_only_after_email_verification(): void
    {
        $plan = Plan::sole();
        $plan->update(['price_minor' => 0, 'is_active' => true]);
        config()->set([
            'platform_account_mail.organization_signup_plan_code' => $plan->code,
            'tenant_operations.enabled' => true,
            'tenant_operations.host' => 'localhost',
            'tenant_operations.username' => 'fixture',
            'tenant_operations.password' => 'fixture',
        ]);
        $email = 'new-organization-'.bin2hex(random_bytes(6)).'@example.test';
        $mailer = \Mockery::mock(\App\Tenancy\Runtime\AccountMail::class);
        $mailer->shouldReceive('ready')->andReturnTrue();
        $code = null;
        $mailer->shouldReceive('send')->once()->withArgs(function ($recipient, $subject, $body) use ($email, &$code) {
            preg_match('/[0-9]{6}/', $body, $parts);
            $code = $parts[0] ?? null;

            return $recipient === $email && $code !== null;
        });
        $this->app->instance(\App\Tenancy\Runtime\AccountMail::class, $mailer);

        $url = '/api/platform/auth/organization-registration/';
        $password = 'disposable-password-1';
        $id = $this->postJson($url.'start', [
            'email' => $email, 'owner_name' => 'New owner', 'organization_name' => 'New organization',
            'password' => $password, 'password_confirmation' => $password,
        ])->assertAccepted()->json('registration_id');
        $this->assertFalse(Organization::where('name', 'New organization')->exists());
        $this->assertFalse(PlatformUser::where('email', $email)->exists());
        $this->postJson($url.'verify', ['registration_id' => $id, 'code' => '000000'])->assertUnprocessable();

        $service = app(\App\Services\Platform\OrganizationRegistration::class);
        $this->assertSame('sent', $service->deliver($id, $mailer));
        $this->assertSame('skipped', $service->deliver($id, $mailer));
        $verification = ['registration_id' => $id, 'code' => $code];
        $this->postJson($url.'verify', $verification)->assertCreated();
        $this->postJson($url.'verify', $verification)->assertUnprocessable();

        $token = $this->postJson('/api/platform/auth/login', ['email' => $email, 'password' => $password])
            ->assertOk()->json('platform_token');
        $organization = Organization::where('name', 'New organization')->sole();
        $this->assertSame($plan->id, $organization->new_store_plan_id);
        $this->withToken($token)->getJson('/api/platform/stores')->assertOk()
            ->assertJsonPath('owned_organizations.0.id', $organization->id)->assertJsonCount(0, 'stores');
        $this->getJson('/api/platform/organizations/'.$organization->id.'/stores')
            ->assertOk()->assertJsonPath('can_create', true);
    }

    public function test_platform_recovery_sends_a_single_use_code_and_revokes_old_access(): void
    {
        $previous = $this->login();
        $mailer = \Mockery::mock(\App\Tenancy\Runtime\AccountMail::class);
        $mailer->shouldReceive('ready')->andReturnTrue();
        $code = null;
        $mailer->shouldReceive('send')->once()->withArgs(function (string $recipient, string $subject, string $body) use (&$code): bool {
            preg_match('/[0-9]{6}/', $body, $parts);
            $code = $parts[0] ?? null;

            return $recipient === $this->owner->email && $code !== null;
        });
        $this->app->instance(\App\Tenancy\Runtime\AccountMail::class, $mailer);

        $this->postJson('/api/platform/auth/recovery/request', ['email' => $this->owner->email])
            ->assertOk()->assertJson(['accepted' => true]);
        $this->postJson('/api/platform/auth/recovery/request', ['email' => 'missing@example.test'])
            ->assertOk()->assertJson(['accepted' => true]);

        $service = app(\App\Services\Platform\AccountRecovery::class);
        $this->assertSame('sent', $service->deliver($this->owner->id, $mailer));
        $this->assertSame('skipped', $service->deliver($this->owner->id, $mailer));
        $data = ['email' => $this->owner->email, 'code' => $code, 'password' => 'new-disposable-password',
            'password_confirmation' => 'new-disposable-password'];
        $this->postJson('/api/platform/auth/recovery/reset', $data)->assertOk()->assertJson(['password_reset' => true]);
        $this->postJson('/api/platform/auth/recovery/reset', $data)->assertUnprocessable();
        $this->withToken($previous)->getJson('/api/platform/me')->assertUnauthorized();
        $this->withoutHeader('Authorization')->postJson('/api/platform/auth/login',
            ['email' => $this->owner->email, 'password' => $data['password']])->assertOk();
    }

    public function test_organization_owner_can_queue_the_first_store_once(): void
    {
        config()->set('tenant_operations.enabled', true);
        $owner = PlatformUser::create(['name' => 'New organization owner', 'email' => 'new-owner@example.test',
            'password' => 'disposable-password', 'status' => 'active']);
        $organization = Organization::create(['name' => 'New organization', 'status' => 'active', 'new_store_plan_id' => Plan::sole()->id]);
        OrganizationMembership::create(['organization_id' => $organization->id, 'platform_user_id' => $owner->id,
            'role' => 'owner', 'status' => 'active']);

        $this->withToken($this->login($owner));
        $this->getJson('/api/platform/stores')->assertOk()->assertJsonCount(0, 'stores')
            ->assertJsonPath('owned_organizations.0.id', $organization->id);
        $url = '/api/platform/organizations/'.$organization->id.'/stores';
        config()->set(['tenant_operations.host' => '', 'tenant_operations.username' => '', 'tenant_operations.password' => '']);
        $this->getJson($url)->assertOk()->assertJsonPath('can_create', false);
        $data = ['request_id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'New shop',
            'slug' => 'new-shop', 'currency' => 'ILS', 'timezone' => 'Asia/Hebron'];
        $this->postJson($url, $data)->assertConflict();
        $this->assertSame(0, $organization->stores()->count());

        $tokenFile = tempnam(sys_get_temp_dir(), 'rp-hostinger-fixture-');
        try {
            file_put_contents($tokenFile, 'test-token-never-used');
            config()->set([
                'tenant_operations.provisioner' => 'hostinger',
                'tenant_operations.host' => 'localhost',
                'tenant_operations.hostinger.account' => 'u123456789',
                'tenant_operations.hostinger.website' => 'example.test',
                'tenant_operations.hostinger.token_file' => $tokenFile,
            ]);
            $this->getJson($url)->assertOk()->assertJsonPath('can_create', true);
            $this->postJson('/api/platform/organizations/'.$this->stores['a']->organization_id.'/stores', $data)->assertForbidden();
            $this->postJson($url, $data)->assertAccepted()->assertJsonPath('provision_status', 'queued');
            $this->postJson($url, $data)->assertAccepted()->assertJsonPath('store_id', $data['request_id']);
            $this->getJson($url)->assertOk()->assertJsonPath('stores.0.provision_status', 'queued');
        } finally {
            unlink($tokenFile);
        }
        $this->assertSame(1, $organization->stores()->count());
        $this->assertSame($organization->new_store_plan_id, Subscription::where('store_id', $data['request_id'])->sole()->plan_id);
        $this->assertSame($owner->id, TenantOperationRun::where('store_id', $data['request_id'])->sole()->owner_id);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::connection('platform')->table('platform_jobs')->count());
    }

    public function test_organization_membership_suspension_blocks_existing_access_and_new_switches(): void
    {
        $membership = OrganizationMembership::create(['organization_id' => $this->stores['a']->organization_id,
            'platform_user_id' => $this->owner->id, 'role' => 'owner', 'status' => 'active']);
        $central = $this->login();
        $token = $this->select($central, 'a');
        $membership->update(['status' => 'suspended']);
        $this->withToken($token)->postJson('/api/me')->assertForbidden();
        $this->withToken($central)->postJson('/api/platform/stores/'.$this->stores['b']->id.'/switch')->assertForbidden();
        $this->assertFalse(app(TenantContext::class)->active());
    }
}
