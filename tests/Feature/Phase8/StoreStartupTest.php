<?php

namespace Tests\Feature\Phase8;

use Tests\Support\Phase8StorefrontTestCase;

class StoreStartupTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_startup_enabled', true);
        foreach ($this->anchors as $db) {
            $db->exec('ALTER TABLE online_store_settings ADD COLUMN public_information TEXT');
        }
        config()->set('platform.storefront_android_releases', [
            $this->stores['a']->id => ['application_id' => 'com.retailplatform.preview.a', 'minimum_build' => 2, 'recommended_build' => 5],
            $this->stores['b']->id => ['application_id' => 'com.retailplatform.preview.b', 'minimum_build' => 1, 'recommended_build' => 3],
        ]);
    }

    public function test_startup_is_scoped_read_only_public_metadata_and_never_a_release_or_database_detail_dump(): void
    {
        foreach (['a', 'b'] as $shop) {
            $response = $this->getStore($shop, 'startup')->assertOk()->assertJsonPath('closed', false)->assertJsonPath('guest_browsing', true)->assertJsonPath('android.application_id', 'com.retailplatform.preview.'.$shop);
            $this->assertSame('https://play.google.com/store/apps/details?id=com.retailplatform.preview.'.$shop, $response->json('android.update_uri'));
            foreach (['database_name', 'connection_config', 'subscription', 'rsc_', 'artifact_sha256'] as $private) {
                $this->assertStringNotContainsString($private, $response->getContent());
            }
            $this->assertSame(1, (int) $this->anchors[$shop]->query('SELECT COUNT(*) FROM online_store_settings')->fetchColumn());
            $this->assertSame(0, (int) $this->anchors[$shop]->query('SELECT view_count FROM online_store_listings')->fetchColumn());
        }
    }

    public function test_maintenance_metadata_remains_readable_while_catalog_and_transactions_stay_closed(): void
    {
        $this->anchors['a']->prepare('UPDATE online_store_settings SET maintenance_mode=1,support_phone=?,public_information=?')->execute(['+970599000111', json_encode(['maintenance' => ['ar' => 'صيانة متجر أ', 'en' => 'Store A maintenance', 'internal' => 'private'], 'secret' => 'do not export'])]);
        $this->getStore('a', 'startup')->assertOk()->assertJsonPath('closed', true)->assertJsonPath('message.ar', 'صيانة متجر أ')->assertJsonPath('support_phone', '+970599000111')->assertJsonMissingPath('message.internal')->assertJsonMissingPath('secret');
        $this->getStore('a', 'catalog')->assertForbidden();
        $this->getStore('a', 'bootstrap')->assertForbidden();
        $this->getStore('b', 'startup')->assertOk()->assertJsonPath('closed', false);
        $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=0,store_enabled=0');
        $this->getStore('a', 'startup')->assertOk()->assertJsonPath('closed', true);
    }

    public function test_inactive_store_or_subscription_returns_only_a_generic_closed_gate_without_opening_tenant_context(): void
    {
        $this->stores['a']->forceFill(['status' => 'suspended'])->save();
        $this->getStore('a', 'startup')->assertOk()->assertJsonPath('closed', true)->assertJsonPath('support_phone', null)->assertJsonCount(0, 'message');
        $this->getStore('a', 'catalog')->assertForbidden();
        $this->stores['a']->forceFill(['status' => 'active'])->save();
        $this->stores['a']->subscriptions()->update(['status' => 'expired']);
        $this->getStore('a', 'startup')->assertOk()->assertJsonPath('closed', true);
        $this->getStore('b', 'startup')->assertOk()->assertJsonPath('closed', false);
    }

    public function test_unknown_build_configuration_is_not_forged_and_invalid_configuration_fails_closed(): void
    {
        config()->set('platform.storefront_android_releases', []);
        $this->getStore('a', 'startup')->assertOk()->assertJsonPath('android.minimum_build', 0)->assertJsonPath('android.application_id', null)->assertJsonPath('android.update_uri', null);
        foreach ([null, [$this->stores['a']->id => ['application_id' => 'https://other.example/app', 'minimum_build' => 1, 'recommended_build' => 5]], [$this->stores['a']->id => ['application_id' => 'com.valid.app', 'minimum_build' => 5, 'recommended_build' => 1]], [$this->stores['a']->id => ['application_id' => 'com.valid.app', 'minimum_build' => '1', 'recommended_build' => 5]]] as $bad) {
            config()->set('platform.storefront_android_releases', $bad);
            $this->getStore('a', 'startup')->assertStatus(503);
        }
    }

    public function test_guest_startup_rejects_cross_selectors_credentials_and_extra_fields_and_respects_feature_gate(): void
    {
        $this->getStore('a', 'startup?store_id='.$this->stores['b']->id)->assertForbidden();
        $this->getStore('a', 'startup?user_id=2')->assertStatus(422);
        $this->withHeader('Authorization', 'Bearer synthetic-forbidden');
        $this->getStore('a', 'startup')->assertUnauthorized();
        $this->flushHeaders();
        $this->withHeader('X-Organization-ID', 'ffffffff-ffff-4fff-8fff-ffffffffffff');
        $this->getStore('a', 'startup')->assertForbidden();
        $this->flushHeaders();
        config()->set('platform.storefront_startup_enabled', false);
        $this->getStore('a', 'startup')->assertStatus(503);
    }

    public function test_export_actual_synthetic_startup_gates_without_secret_or_released_app_claims(): void
    {
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $shop) {
            $bundle[$shop]['open'] = json_decode($this->getStore($shop, 'startup')->assertOk()->getContent());
            $this->anchors[$shop]->prepare('UPDATE online_store_settings SET maintenance_mode=1,public_information=?')->execute([json_encode(['maintenance' => ['ar' => 'صيانة مصطنعة '.$shop, 'en' => 'Synthetic maintenance '.$shop, 'he' => 'תחזוקה לדוגמה']])]);
            $bundle[$shop]['closed'] = json_decode($this->getStore($shop, 'startup')->assertOk()->getContent());
        }
        if (getenv('RETAIL_PHASE8_STARTUP_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/startup-contract.json'),json_encode($bundle,JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }
    }
}
