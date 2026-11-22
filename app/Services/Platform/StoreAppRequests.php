<?php

namespace App\Services\Platform;

use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreAppEvent;
use App\Models\Platform\StoreAppRequest;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StoreAppRequests
{
    public const NEXT = StoreAppReviewRules::NEXT;

    public const LABELS = ['draft' => 'مسودة', 'submitted' => 'بانتظار المراجعة',
        'needs_changes' => 'بحاجة لتعديلات', 'approved' => 'معتمد', 'building' => 'جارٍ تجهيز النسخة',
        'build_failed' => 'تعذر تجهيز النسخة', 'ready_for_review' => 'جاهز للفحص',
        'submitted_to_store' => 'قيد مراجعة متجر النشر', 'published' => 'منشور', 'rejected' => 'مرفوض من متجر النشر'];

    public function save(PlatformUser $actor, string $store, array $data): StoreAppRequest
    {
        if (! config('platform.store_app_requests_enabled')) {
            throw new TenantAccessDenied('store_app_requests_unavailable', 503);
        }

        return app(StoreOperationLock::class)->run($store, function () use ($actor, $store, $data) {
            $member = app(StoreIdentity::class)->member($actor, $store, true);

            return DB::connection('platform')->transaction(function () use ($actor, $store, $data, $member) {
                $row = StoreAppRequest::where('store_id', $store)->lockForUpdate()->first();
                $this->version($row?->version ?? 0, $data['expected_version']);
                if ($row && ! in_array($row->status, ['draft', 'needs_changes'], true)) {
                    throw new TenantAccessDenied('app_request_locked', 409);
                }
                $row ??= new StoreAppRequest(['store_id' => $store, 'requested_by' => $actor->id]);
                $details = array_intersect_key($data, array_flip(['name', 'description', 'languages', 'support_email', 'privacy_url', 'support_url']));
                $row->fill(['details' => $details, 'status' => $data['submit'] ? 'submitted' : 'draft',
                    'version' => ($row->exists ? $row->version : 0) + 1,
                    'branding_snapshot' => app(Branding::class)->payload($member->store)]);
                $row->save();
                $this->event($row, $actor);

                return $row;
            });
        });
    }

    public function review(PlatformUser $actor, string $id, array $data): StoreAppRequest
    {
        if (! config('platform.store_app_requests_enabled')) {
            throw new TenantAccessDenied('store_app_requests_unavailable', 503);
        }
        if (! $actor->canManagePlatform()) {
            throw new TenantAccessDenied('platform_admin_required');
        }

        return DB::connection('platform')->transaction(function () use ($actor, $id, $data) {
            $row = StoreAppRequest::lockForUpdate()->findOrFail($id);
            $this->version($row->version, $data['expected_version']);
            if (! in_array($data['status'], self::NEXT[$row->status] ?? [], true)) {
                throw new TenantAccessDenied('invalid_app_request_transition', 409);
            }
            $errors = StoreAppReviewRules::errors($row->toArray(), $data);
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            if ($data['status'] === 'approved') {
                foreach (['android_id', 'ios_id'] as $field) {
                    if (StoreAppRequest::where($field, $data[$field])->whereKeyNot($row->id)->exists()) {
                        throw ValidationException::withMessages([$field => 'المعرّف مستخدم في طلب آخر.']);
                    }
                    $row->$field = $data[$field];
                }
            }
            $metadata = array_intersect_key($data, array_flip(['note', 'artifact_sha256', 'source_commit', 'app_version', 'build_number', 'store_url']));
            if ($data['status'] === 'ready_for_review') {
                $row->latest_build_number = $data['build_number'];
            }
            $row->fill(['status' => $data['status'], 'review_note' => $data['note'] ?? null,
                'reviewed_by' => $actor->id, 'version' => $row->version + 1])->save();
            $this->event($row, $actor, $metadata);

            return $row;
        });
    }

    private function version(int $current, int $expected): void
    {
        if ($current !== $expected) {
            throw new TenantAccessDenied('app_request_version_conflict', 409);
        }
    }

    private function event(StoreAppRequest $row, PlatformUser $actor, array $metadata = []): void
    {
        StoreAppEvent::create(['request_id' => $row->id, 'actor_id' => $actor->id,
            'status' => $row->status, 'version' => $row->version, 'metadata' => $metadata]);
        app(PlatformAudit::class)->record('store_app.'.$row->status, $row, after: ['store_id' => $row->store_id,
            'version' => $row->version, 'status' => $row->status], actorId: $actor->id);
    }
}
