<?php

namespace App\Services\Platform;

use App\Models\Platform\Organization;
use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformModel;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\Subscription;
use App\Models\Platform\SubscriptionEvent;
use App\Models\Platform\TenantOperationRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PlatformResources
{
    public const RESOURCES = [
        'organizations' => [Organization::class, 'المؤسسات', 'مؤسسة'],
        'stores' => [Store::class, 'المحلات', 'محل'],
        'plans' => [Plan::class, 'الخطط', 'خطة'],
        'subscriptions' => [Subscription::class, 'الاشتراكات', 'اشتراك'],
    ];

    public function definition(string $resource): array
    {
        abort_unless(isset(self::RESOURCES[$resource]), 404);

        return self::RESOURCES[$resource];
    }

    public function validated(Request $request, string $resource, ?PlatformModel $record): array
    {
        $rules = match ($resource) {
            'organizations' => [
                'name' => ['required', 'string', 'max:255'],
                'billing_email' => ['nullable', 'email', 'max:255'],
                'new_store_plan_id' => ['nullable', 'uuid', Rule::exists('platform.plans', 'id')],
                'owner_email' => ['nullable', 'email', 'max:255'],
                'status' => ['required', Rule::in(['active', 'inactive'])],
            ],
            'stores' => [
                'organization_id' => ['required', 'uuid', Rule::exists('platform.organizations', 'id')],
                'name' => ['required', 'string', 'max:255'],
                'slug' => ['required', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', 'max:100', Rule::unique('platform.stores', 'slug')->ignore($record?->id)],
                'business_type' => ['required', Rule::in(['retail'])],
                'timezone' => ['required', 'timezone'],
                'currency' => ['required', 'regex:/^[A-Z]{3}$/D'],
                'status' => ['sometimes', Rule::in(['draft'])],
                'database_name' => ['prohibited'],
                'database_password' => ['prohibited'],
            ],
            'plans' => [
                'name' => ['required', 'string', 'max:255'],
                'code' => ['required', 'regex:/^[a-z0-9_-]+$/D', 'max:80', Rule::unique('platform.plans', 'code')->ignore($record?->id)],
                'price' => ['required', 'regex:/^\d{1,6}(?:\.\d{1,3})?$/D'],
                'currency' => ['required', Rule::in(['ILS', 'USD', 'JOD'])],
                'billing_interval' => ['required', Rule::in(['month', 'year'])],
                'is_active' => ['required', 'boolean'],
                'features' => ['sometimes', 'array', 'max:40'],
                'features.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_.-]*$/D', 'max:80', 'distinct'],
                'features.*.value' => ['required', 'string', 'max:1000'],
            ],
            'subscriptions' => [
                'store_id' => ['required', 'uuid', Rule::exists('platform.stores', 'id')],
                'plan_id' => ['required', 'uuid', Rule::exists('platform.plans', 'id')],
                'status' => ['required', Rule::in(['trial', 'active', 'suspended', 'expired', 'cancelled'])],
                'starts_at' => ['required', 'date_format:Y-m-d'],
                'ends_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_at'],
            ],
        };

        $data = $request->validate($rules);
        if ($resource === 'subscriptions' && $record && $data['store_id'] !== $record->store_id) {
            throw ValidationException::withMessages(['store_id' => 'لا يمكن نقل سجل الاشتراك إلى محل آخر.']);
        }
        if ($resource === 'plans') {
            $precision = $data['currency'] === 'JOD' ? 3 : 2;
            [$whole, $fraction] = array_pad(explode('.', $data['price'], 2), 2, '');
            if (strlen($fraction) > $precision) {
                throw ValidationException::withMessages(['price' => 'دقة السعر لا تطابق العملة المختارة.']);
            }
            $data['price_minor'] = (int) $whole * (10 ** $precision) + (int) str_pad($fraction, $precision, '0');
            unset($data['price']);
        }

        return $data;
    }

    public function save(string $resource, array $data, ?PlatformModel $record): PlatformModel
    {
        [$class] = $this->definition($resource);

        return DB::connection('platform')->transaction(function () use ($resource, $data, $record, $class) {
            $model = $record ? $class::query()->lockForUpdate()->findOrFail($record->id) : new $class;
            if ($model instanceof Store && $model->exists && $model->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'يمكن تعديل مسودة المحل فقط في هذه المرحلة.']);
            }
            if ($model instanceof Subscription) {
                // Serialize competing subscriptions on the store row.
                Store::query()->lockForUpdate()->findOrFail($data['store_id']);
                $plan = Plan::query()->lockForUpdate()->findOrFail($data['plan_id']);
                if (! $plan->is_active && (! $model->exists || $model->plan_id !== $plan->id)) {
                    throw ValidationException::withMessages(['plan_id' => 'اختر خطة متاحة للاشتراك.']);
                }
                if ($data['status'] !== 'cancelled' && Subscription::query()->where('store_id', $data['store_id'])
                    ->where('status', '!=', 'cancelled')->when($model->exists, fn ($q) => $q->where('id', '!=', $model->id))->exists()) {
                    throw ValidationException::withMessages(['store_id' => 'للمحل اشتراك قائم بالفعل. عدّل الاشتراك الحالي أو ألغِه أولًا.']);
                }
            }
            $before = $model->exists ? $this->snapshot($model) : null;
            $features = $data['features'] ?? [];
            $ownerEmail = $data['owner_email'] ?? null;
            unset($data['features'], $data['owner_email']);
            if ($model instanceof Store) {
                unset($data['status']);
            }
            $model->fill($data)->save();
            if ($model instanceof Organization && $ownerEmail !== null) {
                $owner = PlatformUser::where('email', strtolower(trim($ownerEmail)))->lockForUpdate()->first();
                if (! $owner || $owner->status !== 'active' || $owner->is_super_admin) {
                    throw ValidationException::withMessages(['owner_email' => 'اختر بريد حساب نشط على تطبيق الإدارة.']);
                }
                $membership = OrganizationMembership::firstOrCreate(
                    ['organization_id' => $model->id, 'platform_user_id' => $owner->id],
                    ['role' => 'owner', 'status' => 'active'],
                );
                if ($membership->role !== 'owner' || $membership->status !== 'active') {
                    throw ValidationException::withMessages(['owner_email' => 'عضوية هذا الحساب في المؤسسة تحتاج إلى مراجعة.']);
                }
                if ($membership->wasRecentlyCreated) {
                    app(PlatformAudit::class)->record('identity.organization_owner_linked', $membership);
                }
            }
            if ($model instanceof Plan) {
                $model->features()->delete();
                $model->features()->createMany($features);
                $model->unsetRelation('features');
            }
            $model->refresh();
            $after = $this->snapshot($model);
            $action = $before === null ? 'created' : 'updated';
            app(PlatformAudit::class)->record($resource.'.'.$action, $model, $before, $after);
            if ($model instanceof Subscription) {
                SubscriptionEvent::create(['subscription_id' => $model->id, 'actor_id' => app(PlatformApiContext::class)->user?->id ?? Auth::guard('platform')->id(),
                    'action' => $action, 'changes' => ['before' => $before, 'after' => $after]]);
            }

            return $model;
        });
    }

    public function delete(string $resource, PlatformModel $record): void
    {
        DB::connection('platform')->transaction(function () use ($resource, $record): void {
            $record = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
            $blocked = match (true) {
                $record instanceof Organization => $record->stores()->exists(),
                $record instanceof Store => $record->status !== 'draft' || $record->database_name !== null
                    || $record->subscriptions()->exists() || $record->memberships()->exists()
                    || TenantOperationRun::where('store_id', $record->id)->exists(),
                $record instanceof Plan => $record->subscriptions()->exists()
                    || Organization::where('new_store_plan_id', $record->id)->exists(),
                $record instanceof Subscription => $record->status !== 'cancelled',
                default => true,
            };
            if ($blocked) {
                throw ValidationException::withMessages(['record' => 'لا يمكن حذف سجل مرتبط أو قيد الاستخدام. عالج الارتباطات أولًا.']);
            }
            $before = $this->snapshot($record);
            app(PlatformAudit::class)->record($resource.'.deleted', $record, $before);
            if ($record instanceof Subscription) {
                SubscriptionEvent::create(['subscription_id' => $record->id, 'actor_id' => Auth::guard('platform')->id(),
                    'action' => 'deleted', 'changes' => ['before' => $before]]);
            }
            $record->delete();
        });
    }

    private function snapshot(PlatformModel $model): array
    {
        $data = $model->attributesToArray();
        if ($model instanceof Plan) {
            $data['features'] = $model->features()->orderBy('key')->get(['key', 'value'])->toArray();
        }

        return $data;
    }
}
