<?php

namespace Tests\Feature\Phase8;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RetailStaging\UiFixtureFailure;
use Tests\Support\Phase8MemoryTestCase;

use function RetailStaging\uiFixturePlan;
use function RetailStaging\uiFixtureRows;

class DeviceEngagementFixturesTest extends Phase8MemoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('deployment/retail-staging/device_engagement_fixtures.php');
        $db = DB::connection('platform');
        $db->statement('CREATE TABLE online_store_popup_campaigns(id INTEGER PRIMARY KEY,name TEXT,image_path TEXT,title_translations TEXT,content_translations TEXT,button_translations TEXT,theme TEXT,audience_type TEXT,audience_days INTEGER,display_frequency TEXT,action_type TEXT,action_target_id INTEGER,action_url TEXT,is_active INTEGER,starts_at TEXT,ends_at TEXT,priority INTEGER,created_at TEXT,updated_at TEXT)');
        $db->statement('CREATE TABLE admin_notifications(id INTEGER PRIMARY KEY,type TEXT,title TEXT,body TEXT,recipient_user_id INTEGER,data TEXT,is_read INTEGER,read_at TEXT,created_at TEXT,updated_at TEXT)');
    }

    private function plan(): array
    {
        return uiFixturePlan('11111111-1111-4111-8111-111111111111', 'store-a', [2, 3, 4]);
    }

    public function test_preview_is_read_only_and_apply_is_additive_and_preserves_read_state_on_replay(): void
    {
        $db = DB::connection('platform');
        $plan = $this->plan();
        $db->table('admin_notifications')->insert(['id' => 100, 'title' => 'Unrelated', 'body' => 'Leave unchanged']);
        $before = $db->table('admin_notifications')->get()->toArray();
        $this->assertSame(10, uiFixtureRows($db, $plan, false)['pending']);
        $this->assertSame(0, $db->table('online_store_popup_campaigns')->count());
        $this->assertEquals($before, $db->table('admin_notifications')->get()->toArray());
        $first = uiFixtureRows($db, $plan, true);
        $this->assertCount(1, $first['created']['campaign']);
        $this->assertCount(9, $first['created']['notifications']);
        $id = $first['created']['notifications'][0];
        $normalized = array_reverse(json_decode($plan['notifications'][0]['data'], true), true);
        $db->table('admin_notifications')->where('id', $id)->update(['is_read' => 1, 'read_at' => '2026-11-24 12:00:00',
            'data' => json_encode($normalized, JSON_THROW_ON_ERROR)]);
        $this->assertSame([], uiFixtureRows($db, $plan, true)['created']);
        $this->assertSame(0, uiFixtureRows($db, $plan, false)['pending']);
        $this->assertSame(1, (int) $db->table('admin_notifications')->where('id', $id)->value('is_read'));
        $this->assertSame('2026-11-24 12:00:00', $db->table('admin_notifications')->where('id', $id)->value('read_at'));
        $this->assertEquals($before[0], $db->table('admin_notifications')->where('id', 100)->first());
        $this->assertSame(10, $db->table('admin_notifications')->count());
    }

    public function test_changed_notification_prevents_all_new_writes(): void
    {
        $db = DB::connection('platform');
        $plan = $this->plan();
        $row = $plan['notifications'][8];
        $row['body'] = 'Changed after review';
        $db->table('admin_notifications')->insert($row);
        try {
            uiFixtureRows($db, $plan, true);
            $this->fail('A changed existing fixture must stop the batch.');
        } catch (UiFixtureFailure $error) {
            $this->assertSame('existing_ui_fixture_changed', $error->getMessage());
        }
        $this->assertSame(0, $db->table('online_store_popup_campaigns')->count());
        $this->assertSame(1, $db->table('admin_notifications')->count());
    }

    public function test_replay_refuses_a_disabled_campaign_without_reactivating_it(): void
    {
        $db = DB::connection('platform');
        $plan = $this->plan();
        uiFixtureRows($db, $plan, true);
        $db->table('online_store_popup_campaigns')->update(['is_active' => 0]);
        try {
            uiFixtureRows($db, $plan, true);
            $this->fail('A deliberately disabled campaign must not be reactivated.');
        } catch (UiFixtureFailure $error) {
            $this->assertSame('existing_ui_fixture_changed', $error->getMessage());
        }
        $this->assertSame(0, (int) $db->table('online_store_popup_campaigns')->value('is_active'));
        $this->assertSame(9, $db->table('admin_notifications')->count());
    }

    public function test_failed_insert_rolls_back_the_campaign_and_all_inbox_rows(): void
    {
        $db = DB::connection('platform');
        $db->unprepared("CREATE TRIGGER fail_fixture BEFORE INSERT ON admin_notifications BEGIN SELECT RAISE(ABORT, 'Synthetic fixture failure'); END");
        try {
            uiFixtureRows($db, $this->plan(), true);
            $this->fail('The forced write failure must propagate.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Synthetic fixture failure', $error->getMessage());
        }
        $this->assertSame(0, $db->table('online_store_popup_campaigns')->count());
        $this->assertSame(0, $db->table('admin_notifications')->count());
    }

    public function test_fixture_scope_and_recipients_are_fixed_and_cross_shop_targets_are_rejected(): void
    {
        foreach ([['foreign', 'store-a', [2, 3, 4]], ['11111111-1111-4111-8111-111111111111', 'altamayoz', [2, 3, 4]],
            ['11111111-1111-4111-8111-111111111111', 'store-a', [2, 2, 4]]] as $invalid) {
            try {
                uiFixturePlan(...$invalid);
                $this->fail('Invalid scope or recipients must be rejected.');
            } catch (UiFixtureFailure $error) {
                $this->assertContains($error->getMessage(), ['fixture_store_scope', 'fixture_recipients']);
            }
        }
        $a = $this->plan();
        $b = uiFixturePlan('33333333-3333-4333-8333-333333333333', 'altamayoz', [2, 3, 4]);
        $this->assertNotSame($a['campaign']['image_path'], $b['campaign']['image_path']);
        foreach ($a['notifications'] as $row) {
            $this->assertSame('11111111-1111-4111-8111-111111111111', json_decode($row['data'], true)['store_uuid']);
            $this->assertContains($row['recipient_user_id'], [2, 3, 4]);
        }
    }
}
