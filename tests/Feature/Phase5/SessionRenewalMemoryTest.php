<?php

namespace Tests\Feature\Phase5;

use App\Models\Platform\PlatformSession;
use App\Models\Platform\StoreAccessToken;
use App\Services\Platform\CentralIdentity;
use Illuminate\Support\Facades\Http;
use Tests\Support\Phase8MemoryTestCase;

class SessionRenewalMemoryTest extends Phase8MemoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '198.18.0.'.random_int(1, 250)]);
    }

    private function login(bool $remember = false): string
    {
        return $this->postJson('/api/platform/auth/login', ['email' => $this->owner->email,
            'password' => 'disposable-password', 'remember' => $remember])
            ->assertOk()->assertJsonPath('remember', $remember)->json('platform_token');
    }

    private function select(string $central, string $key = 'a'): string
    {
        return $this->withToken($central)->postJson('/api/platform/stores/'.$this->stores[$key]->id.'/switch')
            ->assertOk()->json('store_token');
    }

    public function test_normal_and_remembered_sessions_slide_from_foreground_activity_only(): void
    {
        foreach ([false => 7, true => 30] as $remember => $days) {
            $this->travelTo(now()->startOfSecond());
            $this->withoutHeader('Authorization');
            $central = $this->login((bool) $remember);
            [, $session] = app(CentralIdentity::class)->authenticate($central);
            $this->assertTrue($session->expires_at->equalTo(now()->addDays($days)));
            $previous = $session->expires_at;
            $this->travel($days - 1)->days();
            // Background validation is not user activity and must not slide expiry.
            app(CentralIdentity::class)->requireSession($session);
            $this->assertTrue($session->fresh()->expires_at->equalTo($previous));
            $this->withToken($central)->getJson('/api/platform/me')->assertOk()->assertJsonPath('remember', (bool) $remember);
            $this->assertTrue($session->fresh()->expires_at->equalTo(now()->addDays($days)));
            $this->travelBack();
        }
    }

    public function test_expired_short_grant_renews_without_changing_token_or_store_for_employee_and_owner(): void
    {
        foreach (['owner', 'employee'] as $role) {
            $this->memberships['a']->update(['role' => $role]);
            $this->withoutHeader('Authorization');
            $central = $this->login();
            $bearer = $this->select($central);
            $id = substr(explode('.', $bearer)[0], 4);
            $grant = StoreAccessToken::findOrFail($id);
            $hash = $grant->token_hash;
            $this->travel(61)->minutes();
            $this->withToken($central)->postJson('/api/platform/stores/'.$this->stores['a']->id.'/renew', ['store_token' => $bearer])
                ->assertOk()->assertJsonPath('store_id', $this->stores['a']->id);
            $this->assertSame($hash, $grant->fresh()->token_hash);
            $this->assertTrue($grant->fresh()->expires_at->isFuture());
            $this->assertSame(1, StoreAccessToken::where('platform_session_id', $grant->platform_session_id)->count());
            $this->travelBack();
        }
    }

    public function test_inactivity_limit_cannot_be_revived_by_opening_the_app_after_expiry(): void
    {
        foreach ([false => 7, true => 30] as $remember => $days) {
            $this->withoutHeader('Authorization');
            $central = $this->login((bool) $remember);
            [, $session] = app(CentralIdentity::class)->authenticate($central);
            $lastActivity = $session->last_active_at;
            $this->travel($days)->days();
            $this->travel(1)->seconds();
            $this->withToken($central)->getJson('/api/platform/me')->assertUnauthorized()
                ->assertJsonPath('code', 'platform_session_expired');
            $this->assertTrue($session->fresh()->last_active_at->equalTo($lastActivity));
            $this->travelBack();
        }
    }

    public function test_foreign_session_shop_and_secret_cannot_renew_a_grant(): void
    {
        $first = $this->login();
        $grant = $this->select($first);
        $this->withoutHeader('Authorization');
        $second = $this->login();
        $url = '/api/platform/stores/'.$this->stores['a']->id.'/renew';
        $this->withToken($second)->postJson($url, ['store_token' => $grant])->assertUnauthorized();
        $this->withToken($first)->postJson('/api/platform/stores/'.$this->stores['b']->id.'/renew', ['store_token' => $grant])->assertUnauthorized();
        $this->withToken($first)->postJson($url, ['store_token' => substr($grant, 0, -64).str_repeat('0', 64)])->assertUnauthorized();
    }

    public function test_revocation_and_switching_do_not_allow_old_grants_to_be_resurrected(): void
    {
        $central = $this->login();
        $grant = $this->select($central);
        $url = '/api/platform/stores/'.$this->stores['a']->id.'/renew';
        $this->memberships['a']->update(['role' => 'employee']);
        $this->withToken($central)->postJson($url, ['store_token' => $grant])->assertUnauthorized();
        $grant = $this->select($central);
        $this->select($central, 'b');
        $this->withToken($central)->postJson($url, ['store_token' => $grant])->assertUnauthorized();
    }

    public function test_inactive_account_membership_and_expired_session_stay_closed(): void
    {
        $central = $this->login(true);
        $grant = $this->select($central);
        $url = '/api/platform/stores/'.$this->stores['a']->id.'/renew';
        $this->memberships['a']->update(['status' => 'suspended']);
        $this->withToken($central)->postJson($url, ['store_token' => $grant])->assertForbidden();
        $this->memberships['a']->update(['status' => 'active']);
        $this->owner->forceFill(['status' => 'suspended'])->save();
        $this->withToken($central)->postJson($url, ['store_token' => $grant])->assertUnauthorized();
        $this->owner->forceFill(['status' => 'active'])->save();
        PlatformSession::query()->update(['expires_at' => now()->subSecond()]);
        $this->withToken($central)->getJson('/api/platform/me')->assertUnauthorized();
        $this->withToken($central)->postJson($url, ['store_token' => $grant])->assertUnauthorized();
    }
}
