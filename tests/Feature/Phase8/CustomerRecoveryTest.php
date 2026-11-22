<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\Phase8CustomerTestCase;

class CustomerRecoveryTest extends Phase8CustomerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_recovery_enabled', true);
        Mail::fake();
        foreach ($this->stores as $store) {
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_22_000006_create_online_store_customer_recovery.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function recovery(string $action, array $body, string $shop = 'a', ?string $token = null)
    {
        if ($action === 'verify') {
            $body += ['client_request_id' => (string) Str::uuid()];
        }

        return $this->callStore($shop, 'recovery/'.$action, $body, $token);
    }

    private function requestCode(string $shop = 'a')
    {
        return $this->recovery('request', ['email' => 'customer@example.test'], $shop)->assertOk();
    }

    private function delivery(string $shop = 'a'): array
    {
        $raw = $this->anchors[$shop]->query("SELECT encrypted_payload FROM online_store_customer_recovery_outbox WHERE status='pending' ORDER BY id DESC LIMIT 1")->fetchColumn();

        return json_decode(Crypt::decryptString($raw), true, flags: JSON_THROW_ON_ERROR);
    }

    private function proof(string $shop = 'a'): string
    {
        $this->requestCode($shop);

        return $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => $this->delivery($shop)['otp']], $shop)->assertOk()->json('reset_proof');
    }

    private function resetBody(string $proof, array $changes = []): array
    {
        return array_replace(['reset_proof' => $proof, 'password' => 'new-synthetic-password', 'password_confirmation' => 'new-synthetic-password', 'client_request_id' => (string) Str::uuid()], $changes);
    }

    public function test_generic_request_encrypts_expiring_delivery_and_never_sends_or_exposes_code(): void
    {
        $this->create();
        $existing = $this->requestCode();
        $missing = $this->recovery('request', ['email' => 'missing@example.test'])->assertOk();
        $this->assertSame($existing->json(), $missing->json());
        $existing->assertJsonMissingPath('otp')->assertJsonMissingPath('user_id')->assertJsonMissingPath('reset_proof');
        $delivery = $this->delivery();
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/D', $delivery['otp']);
        $this->assertSame($this->stores['a']->id, $delivery['store_id']);
        $this->assertSame('s/store-a/account/recovery?store_id='.$this->stores['a']->id, $delivery['recovery_path']);
        $row = $this->anchors['a']->query('SELECT * FROM online_store_customer_recovery')->fetch(\PDO::FETCH_ASSOC);
        $this->assertTrue(Hash::check($delivery['otp'], $row['otp_hash']));
        $raw = $this->anchors['a']->query('SELECT encrypted_payload FROM online_store_customer_recovery_outbox')->fetchColumn();
        $this->assertStringNotContainsString('customer@example.test', $raw);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM online_store_customer_recovery')->fetchColumn());
    }

    public function test_same_ids_email_and_even_same_otp_cannot_cross_store_or_account(): void
    {
        $this->create();
        $this->create('b');
        $this->requestCode();
        $otp = $this->delivery()['otp'];
        $this->recovery('verify', ['email' => 'other@example.test', 'otp' => $otp])->assertUnprocessable();
        $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => $otp], 'b')->assertUnprocessable();
        $proof = $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => $otp])->assertOk()->json('reset_proof');
        $this->recovery('reset', $this->resetBody($proof), 'b')->assertUnprocessable();
        $this->recovery('reset', $this->resetBody($proof))->assertOk();
        $this->login('b');
    }

    public function test_verify_is_once_proof_is_hashed_and_reset_revokes_sessions_without_financial_changes(): void
    {
        $this->create();
        $token = $this->login();
        $other = $this->login();
        $db = $this->anchors['a'];
        $customer = $db->query('SELECT * FROM customers')->fetchAll();
        $this->requestCode();
        $otp = $this->delivery()['otp'];
        $verify = $this->recovery('verify', ['email' => ' CUSTOMER@example.test ', 'otp' => $otp])->assertOk();
        $proof = $verify->json('reset_proof');
        $this->assertSame(hash('sha256', $proof), $db->query('SELECT proof_hash FROM online_store_customer_recovery')->fetchColumn());
        $this->assertNull($db->query('SELECT encrypted_payload FROM online_store_customer_recovery_outbox')->fetchColumn());
        $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => $otp])->assertUnprocessable();
        $body = $this->resetBody($proof);
        $this->recovery('reset', $body)->assertOk()->assertJsonPath('password_reset', true)->assertJsonPath('replayed', false);
        $this->recovery('reset', $body)->assertOk()->assertJsonPath('replayed', true);
        $this->recovery('reset', array_replace($body, ['client_request_id' => (string) Str::uuid()]))->assertUnprocessable();
        $this->recovery('reset', array_replace($body, ['password' => 'different-password', 'password_confirmation' => 'different-password']))->assertUnprocessable();
        $this->callStore('a', 'me', token: $token)->assertUnauthorized();
        $this->callStore('a', 'me', token: $other)->assertUnauthorized();
        $this->callStore('a', 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertUnauthorized();
        $this->callStore('a', 'login', ['email' => 'customer@example.test', 'password' => 'new-synthetic-password'])->assertOk();
        $this->assertSame($customer, $db->query('SELECT * FROM customers')->fetchAll());
        $audit = implode(' ', $db->query("SELECT after_values FROM online_store_audit_events WHERE entity_type='customer_recovery'")->fetchAll(\PDO::FETCH_COLUMN));
        foreach ([$otp, $proof, 'customer@example.test', 'new-synthetic-password'] as $secret) {
            $this->assertStringNotContainsString($secret, $audit);
        }
    }

    public function test_lost_verification_response_replays_only_same_uuid_without_second_proof_or_audit(): void
    {
        $this->create();
        $this->requestCode();
        $body = ['email' => 'customer@example.test', 'otp' => $this->delivery()['otp'], 'client_request_id' => (string) Str::uuid()];
        $first = $this->recovery('verify', $body)->assertOk()->assertJsonPath('replayed', false);
        $count = $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_audit_events')->fetchColumn();
        $this->recovery('verify', $body)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('reset_proof', $first->json('reset_proof'));
        $this->assertSame($count, $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_audit_events')->fetchColumn());
        $this->recovery('verify', array_replace($body, ['client_request_id' => (string) Str::uuid()]))->assertUnprocessable();
    }

    public function test_missing_admin_blocked_archived_unverified_and_cancelled_accounts_are_generic_ineligible(): void
    {
        foreach (['admin', 'blocked', 'archived', 'unverified', 'cancelled'] as $case) {
            // Separate synthetic identities avoid shared request throttles.
            $email = $case.'@example.test';
            $this->callStore('a', 'register', $this->account(['email' => $email]))->assertCreated();
            $db = $this->anchors['a'];
            $id = (int) $db->query("SELECT id FROM users WHERE email='{$email}'")->fetchColumn();
            match ($case) {
                'admin' => $db->exec("UPDATE users SET type='Admin' WHERE id={$id}"),'blocked' => $db->exec("UPDATE users SET is_blocked=1 WHERE id={$id}"),'archived' => $db->exec("UPDATE users SET deleted_at='2026-01-01' WHERE id={$id}"),'unverified' => $db->exec("UPDATE online_store_account_links SET verified_at=NULL WHERE user_id={$id}"),'cancelled' => $db->exec("UPDATE customers SET is_canceled=1 WHERE id=(SELECT customer_id FROM online_store_account_links WHERE user_id={$id})")
            };
            $this->recovery('request', ['email' => $email])->assertOk()->assertJsonPath('accepted', true);
            $this->recovery('verify', ['email' => $email, 'otp' => '123456'])->assertUnprocessable();
        }
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_recovery')->fetchColumn());
    }

    public function test_request_limits_count_missing_identities_and_resend_does_not_reset_verify_budget(): void
    {
        $this->create();
        $this->requestCode();
        for ($i = 0; $i < 4; $i++) {
            $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => '000000'])->assertUnprocessable();
        }
        $old = $this->delivery()['otp'];
        $this->requestCode();
        $fresh = $this->delivery()['otp'];
        $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => '000000'])->assertUnprocessable();
        $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => $fresh])->assertUnprocessable();
        $this->requestCode();
        $this->requestCode();
        $this->assertSame(3, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_recovery')->fetchColumn());
        $this->create('b');
        $this->proof('b');
        $this->assertSame(1, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM online_store_customer_recovery')->fetchColumn());
    }

    public function test_new_challenge_supersedes_old_code_and_proof_and_scrubs_old_delivery(): void
    {
        $this->create();
        $first = $this->proof();
        $this->requestCode();
        $this->recovery('reset', $this->resetBody($first))->assertUnprocessable();
        $db = $this->anchors['a'];
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM online_store_customer_recovery_outbox WHERE encrypted_payload IS NOT NULL')->fetchColumn());
        $proof = $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => $this->delivery()['otp']])->assertOk()->json('reset_proof');
        $this->recovery('reset', $this->resetBody($proof))->assertOk();
    }

    public function test_expired_or_changed_credentials_email_and_account_state_fail_closed(): void
    {
        $this->create();
        $this->requestCode();
        $otp = $this->delivery()['otp'];
        $db = $this->anchors['a'];
        $db->exec("UPDATE online_store_customer_recovery SET expires_at='2000-01-01'");
        $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => $otp])->assertUnprocessable();
        $proof = $this->proof();
        $db->exec("UPDATE online_store_customer_recovery SET proof_expires_at='2000-01-01'");
        $this->recovery('reset', $this->resetBody($proof))->assertUnprocessable();
        $proof = $this->proof();
        $db->exec("UPDATE users SET email='changed@example.test'");
        $this->recovery('reset', $this->resetBody($proof))->assertUnprocessable();
    }

    public function test_password_change_after_issue_or_after_completed_reset_invalidates_proof_and_replay(): void
    {
        $this->create();
        $proof = $this->proof();
        $db = $this->anchors['a'];
        $stmt = $db->prepare('UPDATE users SET password=?');
        $stmt->execute([Hash::make('changed-password')]);
        $this->recovery('reset', $this->resetBody($proof))->assertUnprocessable();
        $proof = $this->proof();
        $body = $this->resetBody($proof);
        $this->recovery('reset', $body)->assertOk();
        $stmt->execute([Hash::make('later-password')]);
        $this->recovery('reset', $body)->assertUnprocessable();
    }

    public function test_guest_selectors_flags_and_validation_are_enforced_before_effects(): void
    {
        $this->create();
        $token = $this->login();
        $this->recovery('request', ['email' => 'customer@example.test'], 'a', token: $token)->assertUnauthorized();
        $this->recovery('request', ['email' => 'customer@example.test', 'user_id' => 1])->assertUnprocessable();
        $this->recovery('request', ['email' => 'customer@example.test', 'store_id' => $this->stores['b']->id])->assertForbidden();
        $this->recovery('request', ['email' => 'invalid'])->assertUnprocessable();
        config()->set('platform.storefront_recovery_enabled', false);
        $this->requestCodeDisabled();
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_recovery')->fetchColumn());
    }

    private function requestCodeDisabled(): void
    {
        $this->recovery('request', ['email' => 'customer@example.test'])->assertStatus(503);
    }

    public function test_audit_failure_rolls_back_challenge_outbox_password_and_session_revocation(): void
    {
        $this->create();
        $token = $this->login();
        $proof = $this->proof();
        $db = $this->anchors['a'];
        $db->exec("CREATE TRIGGER fail_recovery_audit BEFORE INSERT ON online_store_audit_events WHEN NEW.entity_type='customer_recovery' BEGIN SELECT RAISE(ABORT,'synthetic audit failure'); END");
        $this->recovery('reset', $this->resetBody($proof))->assertStatus(500);
        $this->callStore('a', 'me', token: $token)->assertOk();
        $this->login();
        $before = $db->query('SELECT COUNT(*) FROM online_store_customer_recovery_outbox')->fetchColumn();
        $this->requestCodeFailure();
        $this->assertSame($before, $db->query('SELECT COUNT(*) FROM online_store_customer_recovery_outbox')->fetchColumn());
        $this->assertNull($db->query('SELECT used_at FROM online_store_customer_recovery')->fetchColumn());
    }

    private function requestCodeFailure(): void
    {
        $this->recovery('request', ['email' => 'customer@example.test'])->assertStatus(500);
    }

    public function test_exports_synthetic_recovery_contracts_without_codes_credentials_or_usable_proofs(): void
    {
        $exports = [];
        foreach (['a', 'b'] as $shop) {
            $this->create($shop);
            $requested = $this->requestCode($shop)->json();
            $verified = $this->recovery('verify', ['email' => 'customer@example.test', 'otp' => $this->delivery($shop)['otp']], $shop)->assertOk()->json();
            $reset = $this->recovery('reset', $this->resetBody($verified['reset_proof']), $shop)->assertOk()->json();
            $verified['reset_proof'] = 'rsr_'.$this->stores[$shop]->id.'.'.str_repeat('a', 64);
            $exports[$shop] = ['request' => $requested, 'verify' => $verified, 'reset' => $reset];
        }
        if (getenv('RETAIL_PHASE8_RECOVERY_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/recovery-contract.json'), json_encode($exports, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
        $this->assertNotSame($exports['a']['verify']['reset_proof'], $exports['b']['verify']['reset_proof']);
        Mail::assertNothingSent();
    }
}
