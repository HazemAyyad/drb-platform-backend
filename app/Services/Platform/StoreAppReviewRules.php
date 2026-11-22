<?php

namespace App\Services\Platform;

/** Pure review rules: no application boot, connections, files or network. */
final class StoreAppReviewRules
{
    public const NEXT = [
        'submitted' => ['needs_changes', 'approved'],
        'approved' => ['building', 'needs_changes'],
        'building' => ['build_failed', 'ready_for_review'],
        'build_failed' => ['building', 'needs_changes'],
        'ready_for_review' => ['submitted_to_store', 'building'],
        'submitted_to_store' => ['published', 'rejected'],
        'rejected' => ['building', 'needs_changes'],
        'published' => ['building'],
    ];

    public static function errors(array $current, array $next): array
    {
        $errors = [];
        $state = $next['status'] ?? '';
        if (($current['version'] ?? null) !== ($next['expected_version'] ?? null)) {
            $errors['expected_version'] = 'تغير الطلب. حدّث الصفحة قبل الحفظ.';
        }
        if (! in_array($state, self::NEXT[$current['status'] ?? ''] ?? [], true)) {
            $errors['status'] = 'انتقال غير مسموح.';
        }
        if ($state === 'approved') {
            foreach (['android_id', 'ios_id'] as $field) {
                $id = $next[$field] ?? '';
                if (! preg_match('/^[a-z][a-z0-9]*(\.[a-z][a-z0-9]*){2,}$/D', $id)
                    || strlen($id) > 180
                    || in_array($id, ['com.mahm.doctor_bike', 'com.application.doctorbike', 'com.retailplatform.admin'], true)
                    || (! empty($current[$field]) && $current[$field] !== $id)) {
                    $errors[$field] = 'معرّف مستقل وثابت مطلوب.';
                }
            }
        }
        foreach (match ($state) {
            'ready_for_review' => ['artifact_sha256', 'source_commit', 'app_version', 'build_number'],
            'published' => ['store_url'],
            'needs_changes', 'build_failed', 'rejected' => ['note'],
            default => [],
        } as $required) {
            if (empty($next[$required])) {
                $errors[$required] = 'هذا الحقل مطلوب لهذه الحالة.';
            }
        }
        if ($state === 'ready_for_review' && ($next['build_number'] ?? 0) <= ($current['latest_build_number'] ?? 0)) {
            $errors['build_number'] = 'رقم البناء يجب أن يزيد عن آخر نسخة جاهزة.';
        }

        return $errors;
    }
}
