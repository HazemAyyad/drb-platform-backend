<?php

namespace Tests\Feature\Phase9;

use App\Models\AppSetting;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\MetaConversationPoll;
use Illuminate\Support\Facades\Http;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase9RuntimeTestCase;

class MetaConversationPollTest extends Phase9RuntimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            $page = $key === 'a' ? '111' : '333';
            $ig = $key === 'a' ? '222' : '444';
            app(IntegrationConnections::class)->save($store->id, 'meta', ['page_id' => $page, 'instagram_business_account_id' => $ig,
                'page_access_token' => 'synthetic-meta-'.$key, 'app_secret' => '', 'verify_token' => 'synthetic-verify', 'receive_mode' => 'poll'], true);
            app(TenantExecution::class)->run($store, fn () => AppSetting::set('platform_meta_poll_'.hash('sha256', $page.'|'.$ig),
                json_encode(['baseline' => now()->subMinutes(10)->timestamp])));
        }
    }

    private function message(string $id, string $from, string $to, string $body, bool $old = false): array
    {
        return ['id' => $id, 'message' => $body, 'created_time' => ($old ? now()->subDay() : now()->subMinute())->toIso8601String(),
            'from' => ['id' => $from, 'name' => 'Synthetic sender'], 'to' => ['data' => [['id' => $to]]]];
    }

    public function test_poll_preserves_both_directions_and_does_not_notify_history_or_duplicate_messages(): void
    {
        Http::fake(function ($request) {
            if (! str_contains($request->url(), '/111/conversations')) return Http::response(['data' => []]);
            $messages = ($request['platform'] ?? null) === 'INSTAGRAM'
                ? [$this->message('ig-new', '77', '222', 'Synthetic Instagram message')]
                : [$this->message('fb-out', '111', '99', 'Synthetic outgoing'), $this->message('fb-new', '99', '111', 'Synthetic incoming'),
                    $this->message('fb-old', '99', '111', 'Synthetic history', true), $this->message('foreign', '555', '666', 'Must be ignored')];

            return Http::response(['data' => [['id' => ($request['platform'] ?? null) === 'INSTAGRAM' ? 't_ig' : 't_fb', 'messages' => ['data' => $messages]]]]);
        });
        $first = app(MetaConversationPoll::class)->execute($this->stores['a']);
        $this->assertSame(4, $first['imported']);
        $this->assertSame(2, $first['notified']);
        $this->assertSame(4, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM social_messages')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM social_messages')->fetchColumn());
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT SUM(unread_count) FROM social_conversations')->fetchColumn());
        $again = app(MetaConversationPoll::class)->execute($this->stores['a']);
        $this->assertSame(0, $again['imported']);
        $this->assertSame(0, $again['notified']);
        $this->assertSame(0, app(MetaConversationPoll::class)->execute($this->stores['b'])['imported']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/333/conversations') && $request->hasHeader('Authorization', 'Bearer synthetic-meta-b'));
    }

    public function test_backfill_uses_opaque_cursor_without_following_the_provider_next_url(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/t_fb/messages')) {
                $this->assertSame('synthetic-cursor', $request['after']);
                return Http::response(['data' => [$this->message('tail-old', '99', '111', 'Synthetic tail', true)]]);
            }
            if (($request['platform'] ?? null) === 'INSTAGRAM') return Http::response(['data' => []]);

            return Http::response(['data' => [['id' => 't_fb', 'messages' => ['data' => [$this->message('head-new', '99', '111', 'Synthetic head')],
                'paging' => ['next' => 'https://untrusted.example/receive-token', 'cursors' => ['after' => 'synthetic-cursor']]]]]]);
        });
        app(MetaConversationPoll::class)->execute($this->stores['a']);
        $second = app(MetaConversationPoll::class)->execute($this->stores['a']);
        $this->assertSame(1, $second['imported']);
        $this->assertSame(0, $second['notified']);
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM social_messages')->fetchColumn());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'untrusted.example'));
    }

    public function test_conversation_scan_reaches_threads_beyond_the_first_page_without_reimporting_history(): void
    {
        Http::fake(function ($request) {
            if (($request['platform'] ?? null) === 'INSTAGRAM') return Http::response(['data' => []]);
            if (($request['after'] ?? null) === 'older-threads') {
                return Http::response(['data' => [['id' => 'older_thread', 'messages' => ['data' => [
                    $this->message('older-thread-message', '98', '111', 'Older conversation', true),
                ]]]]]);
            }

            return Http::response(['data' => [['id' => 'recent_thread', 'messages' => ['data' => [
                $this->message('recent-thread-message', '99', '111', 'Recent conversation'),
            ]]]], 'paging' => ['next' => 'https://untrusted.example/leak', 'cursors' => ['after' => 'older-threads']]]);
        });
        $first = app(MetaConversationPoll::class)->execute($this->stores['a']);
        $this->assertSame(1, $first['imported']);
        $second = app(MetaConversationPoll::class)->execute($this->stores['a']);
        $this->assertSame(1, $second['imported']);
        $this->assertSame(0, $second['notified']);
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM social_messages')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM social_messages')->fetchColumn());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'untrusted.example'));
    }

    public function test_provider_reads_do_not_lock_business_operations_and_stale_cursors_are_rejected(): void
    {
        $changed = false;
        Http::fake(function () use (&$changed) {
            app(\App\Tenancy\Operations\StoreOperationLock::class)->run($this->stores['a']->id, function () {});
            if (!$changed) {
                $changed = true;
                AppSetting::set('platform_meta_poll_'.hash('sha256', '111|222'), json_encode(['baseline' => now()->timestamp, 'changed' => true]));
            }
            return Http::response(['data' => []]);
        });
        try {
            app(MetaConversationPoll::class)->execute($this->stores['a']);
            $this->fail('A cursor changed during HTTP must not be overwritten.');
        } catch (\App\Tenancy\Operations\OperationFailed $error) {
            $this->assertSame('meta_poll_state_changed', $error->getMessage());
        }
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM social_messages')->fetchColumn());
    }
}
