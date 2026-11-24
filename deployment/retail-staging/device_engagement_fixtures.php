<?php

declare(strict_types=1);

namespace RetailStaging;

use Illuminate\Database\Connection;
use RuntimeException;

final class UiFixtureFailure extends RuntimeException {}

function uiAssert(bool $valid, string $code): void
{
    if (! $valid) {
        throw new UiFixtureFailure($code);
    }
}

function uiFixturePlan(string $store, string $slug, array $recipients): array
{
    $scopes = ['store-a' => '11111111-1111-4111-8111-111111111111',
        'altamayoz' => '33333333-3333-4333-8333-333333333333'];
    uiAssert(($scopes[$slug] ?? null) === $store, 'fixture_store_scope');
    uiAssert(count($recipients) === 3 && count(array_unique($recipients)) === 3
        && count(array_filter($recipients, fn ($id) => is_int($id) && $id > 0)) === 3, 'fixture_recipients');
    $tag = 'qa-phase8-ui-v1:'.$slug;
    $encode = fn ($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $campaign = ['name' => $tag, 'image_path' => 'tenants/'.$store.'/public/preview-product-1.png',
        'title_translations' => $encode(['ar' => 'حملة تجريبية — '.$slug, 'en' => 'QA campaign — '.$slug, 'he' => 'מבצע בדיקה — '.$slug]),
        'content_translations' => $encode(['ar' => 'فحص ظهور الحملة وفتح المنتج. بيانات مصطنعة فقط.', 'en' => 'Synthetic campaign and product navigation check.', 'he' => 'בדיקת מבצע ומעבר למוצר. נתונים לדוגמה בלבד.']),
        'button_translations' => $encode(['ar' => 'افتح المنتج', 'en' => 'Open product', 'he' => 'פתיחת מוצר']),
        'theme' => 'brand', 'audience_type' => 'all', 'audience_days' => null,
        'display_frequency' => 'once_per_session', 'action_type' => 'listing', 'action_target_id' => 1,
        'action_url' => null, 'is_active' => 1, 'starts_at' => null, 'ends_at' => null, 'priority' => 100];
    $notifications = [];
    foreach ($recipients as $recipient) {
        foreach (['product' => ['listing', 1], 'unavailable' => ['listing', 9999999999999], 'home' => ['home', null]] as $kind => [$type, $target]) {
            $notifications[] = ['type' => 'store_broadcast', 'title' => 'QA8 '.$slug.' — '.$kind,
                'body' => 'إشعار فحص مصطنع فقط — synthetic test notification.', 'recipient_user_id' => $recipient,
                'data' => $encode(['_qa_fixture' => $tag, 'store_uuid' => $store, 'destination_type' => $type,
                    ...($target === null ? [] : ['destination_id' => $target])]), 'is_read' => 0, 'read_at' => null];
        }
    }

    return ['campaign' => $campaign, 'notifications' => $notifications];
}

function uiFixtureRows(Connection $connection, array $plan, bool $apply): array
{
    $job = function () use ($connection, $plan, $apply): array {
        $pending = [];
        $existing = [];
        foreach (['campaign' => [$plan['campaign']], 'notifications' => $plan['notifications']] as $kind => $rows) {
            $table = $kind === 'campaign' ? 'online_store_popup_campaigns' : 'admin_notifications';
            foreach ($rows as $row) {
                $query = $connection->table($table);
                if ($kind === 'campaign') {
                    $query->where('name', $row['name']);
                } else {
                    $query->where('type', $row['type'])->where('recipient_user_id', $row['recipient_user_id'])->where('title', $row['title']);
                }
                $actual = ($apply ? $query->lockForUpdate() : $query)->get();
                uiAssert($actual->count() <= 1, 'duplicate_ui_fixture');
                if ($actual->isEmpty()) {
                    $pending[] = [$kind, $table, $row];

                    continue;
                }
                $actual = (array) $actual->first();
                foreach ($row as $key => $value) {
                    // Reading a notification never makes a subsequent seed unread again.
                    if ($kind === 'notifications' && in_array($key, ['is_read', 'read_at'], true)) {
                        continue;
                    }
                    $stored = $actual[$key] ?? null;
                    if (in_array($key, ['data', 'title_translations', 'content_translations', 'button_translations'], true)) {
                        $left = json_decode((string) $stored, true, 16, JSON_THROW_ON_ERROR);
                        $right = json_decode((string) $value, true, 16, JSON_THROW_ON_ERROR);
                        ksort($left);
                        ksort($right);
                        uiAssert($left === $right, 'existing_ui_fixture_changed');
                    } else {
                        uiAssert($value === null ? $stored === null : (string) $stored === (string) $value, 'existing_ui_fixture_changed');
                    }
                }
                $existing[$kind][] = (int) $actual['id'];
            }
        }
        $created = [];
        if ($apply) {
            foreach ($pending as [$kind, $table, $row]) {
                $created[$kind][] = $connection->table($table)->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
            }
        }

        return ['pending' => count($pending), 'created' => $created, 'existing' => $existing, 'applied' => $apply];
    };

    return $apply ? $connection->transaction($job) : $job();
}
