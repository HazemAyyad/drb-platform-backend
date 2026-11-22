<?php

namespace Tests\Unit\Platform;

use App\Services\Platform\StoreAppReviewRules;
use PHPUnit\Framework\TestCase;

class StoreAppReviewRulesTest extends TestCase
{
    public function test_approval_requires_independent_immutable_ids_and_current_revision(): void
    {
        $current = ['status' => 'submitted', 'version' => 2, 'android_id' => 'com.example.storea', 'ios_id' => null];
        $valid = ['status' => 'approved', 'expected_version' => 2, 'android_id' => 'com.example.storea', 'ios_id' => 'com.example.storea'];
        $this->assertSame([], StoreAppReviewRules::errors($current, $valid));
        $this->assertArrayHasKey('expected_version', StoreAppReviewRules::errors($current, array_replace($valid, ['expected_version' => 1])));
        foreach (['com.mahm.doctor_bike', 'com.application.doctorbike', 'com.other.store', 'invalid/id'] as $id) {
            $this->assertArrayHasKey('android_id', StoreAppReviewRules::errors($current, array_replace($valid, ['android_id' => $id])));
        }
    }

    public function test_build_retry_and_monotonic_release_evidence(): void
    {
        $this->assertSame([], StoreAppReviewRules::errors(['status' => 'build_failed', 'version' => 4], ['status' => 'building', 'expected_version' => 4]));
        $current = ['status' => 'building', 'version' => 5, 'latest_build_number' => 11];
        $next = ['status' => 'ready_for_review', 'expected_version' => 5];
        $errors = StoreAppReviewRules::errors($current, $next);
        foreach (['artifact_sha256', 'source_commit', 'app_version', 'build_number'] as $field) {
            $this->assertArrayHasKey($field, $errors);
        }
        $next += ['artifact_sha256' => str_repeat('a', 64), 'source_commit' => str_repeat('b', 40), 'app_version' => '1.2.0', 'build_number' => 12];
        $this->assertSame([], StoreAppReviewRules::errors($current, $next));
        $this->assertArrayHasKey('build_number', StoreAppReviewRules::errors($current, array_replace($next, ['build_number' => 11])));
    }

    public function test_publication_cannot_skip_review_and_failure_requires_reason(): void
    {
        $this->assertArrayHasKey('status', StoreAppReviewRules::errors(['status' => 'submitted', 'version' => 1], ['status' => 'published', 'expected_version' => 1, 'store_url' => 'https://example.test/app']));
        $this->assertArrayHasKey('store_url', StoreAppReviewRules::errors(['status' => 'submitted_to_store', 'version' => 7], ['status' => 'published', 'expected_version' => 7]));
        $this->assertArrayHasKey('note', StoreAppReviewRules::errors(['status' => 'building', 'version' => 3], ['status' => 'build_failed', 'expected_version' => 3]));
    }
}
