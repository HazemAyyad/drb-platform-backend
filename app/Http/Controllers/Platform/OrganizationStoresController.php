<?php

namespace App\Http\Controllers\Platform;

use App\Services\Platform\StoreActivity;
use Illuminate\Validation\Rule;

use App\Http\Controllers\Controller;
use App\Models\Platform\Organization;
use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\StoreBranding;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\TenantOperationRun;
use App\Services\Platform\PlatformApiContext;
use App\Services\Platform\Branding;
use App\Services\Platform\PlatformAudit;
use App\Services\Platform\PlatformResources;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\TenantOperations;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrganizationStoresController extends Controller
{
    public static function ownedBy(PlatformUser $user): Builder
    {
        return Organization::where('status', 'active')->whereIn('id',
            OrganizationMembership::where('platform_user_id', $user->id)
                ->where('role', 'owner')->where('status', 'active')->select('organization_id'));
    }

    public function index(string $organization, PlatformApiContext $context, TenantOperations $operations)
    {
        $org = $this->requireOwner($context, $organization);
        $stores = $org->stores()->orderBy('name')->get();
        $memberships = StoreMembership::whereIn('store_id', $stores->modelKeys())
            ->where('platform_user_id', $context->user->id)->where('role', 'owner')->get()->keyBy('store_id');
        $runs = TenantOperationRun::whereIn('store_id', $stores->modelKeys())->where('kind', 'provision')->get()->keyBy('store_id');
        $brands = StoreBranding::whereIn('store_id', $stores->modelKeys())->get()->keyBy('store_id');
        $branding = app(Branding::class);
        $enabled = $operations->canQueueOrganizationProvision();
        $plan = Plan::find($org->new_store_plan_id);

        return response()->json([
            'organization' => $org->only(['id', 'name', 'billing_email']) + [
                'plan' => $plan?->only(['name', 'price_minor', 'is_active']),
                'preferred_business_type' => $org->preferred_business_type,
                'creatable_business_types' => StoreActivity::creatable(),
            ],
            'can_create' => $enabled && $plan?->is_active === true,
            'stores' => $stores->map(function (Store $store) use ($memberships, $runs, $brands, $branding, $context, $enabled) {
                $run = $runs->get($store->id);
                $canManage = false;
                if ($membership = $memberships->get($store->id)) {
                    try {
                        app(StoreResolver::class)->requireMembership($membership->setRelation('store', $store));
                        $canManage = true;
                    } catch (TenantAccessDenied) {
                        // The store can be listed while its dashboard is unavailable.
                    }
                }

                return $store->only(['id', 'name', 'slug', 'status', 'timezone', 'currency', 'contact_email', 'contact_phone']) + [
                    'business_type' => $store->business_type,
                    'branding' => $branding->pickerPayload($store, $brands->get($store->id)),
                    'provision_status' => $run?->status,
                    'can_manage' => $canManage,
                    'can_retry' => $enabled && $run?->status === 'failed' && $run->owner_id === $context->user->id
                        && $run->idempotency_key === 'organization:'.$store->id,
                ];
            }),
        ]);
    }

    public function updateOrganization(string $organization, Request $request, PlatformApiContext $context)
    {
        $this->requireOwner($context, $organization);
        $data = $request->validate(['name' => 'required|string|max:255', 'billing_email' => 'required|email|max:255']);
        $record = DB::connection('platform')->transaction(function () use ($organization, $context, $data) {
            $record = $this->requireOwner($context, $organization, lock: true);
            $before = $record->only(array_keys($data));
            $record->update($data);
            app(PlatformAudit::class)->record('organizations.profile_updated', $record, $before, $data);

            return $record;
        });

        return response()->json(['organization' => $record->only(['id', 'name', 'billing_email'])]);
    }

    public function store(string $organization, Request $request, PlatformApiContext $context, PlatformResources $resources, TenantOperations $operations)
    {
        $this->requireOwner($context, $organization);
        $data = $request->validate([
            'request_id' => 'required|uuid',
            'name' => 'required|string|max:255',
            'slug' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'timezone' => 'required|timezone',
            'currency' => 'required|in:ILS,USD,JOD',
            'business_type' => ['sometimes', 'string', Rule::in(StoreActivity::creatable())],
        ] + $this->contactRules());
        $logo = $this->takeLogo($data);
        $id = strtolower($data['request_id']);
        unset($data['request_id']);
        $data['business_type'] ??= 'retail';

        try {
            $run = DB::connection('platform')->transaction(function () use ($organization, $context, $data, $logo, $id, $resources, $operations) {
                $org = $this->requireOwner($context, $organization, lock: true);
                $existing = Store::find($id);
                if ($existing) {
                    $run = $existing->organization_id === $org->id && $existing->only(array_keys($data)) == $data
                        ? $this->provisionRun($existing, $context)->first()
                        : null;
                    if (! $run || ($logo !== null && StoreBranding::where('store_id', $id)->value('logo_base64') !== $logo)) {
                        throw new TenantAccessDenied('organization_store_request_conflict', 409);
                    }

                    return $run;
                }
                if (! $operations->canQueueOrganizationProvision()) {
                    throw new TenantAccessDenied('organization_provisioner_unavailable', 409);
                }
                $plan = Plan::lockForUpdate()->find($org->new_store_plan_id);
                if (! $plan?->is_active) {
                    throw new TenantAccessDenied('organization_store_plan_required', 409);
                }
                if (Store::where('slug', $data['slug'])->exists()) {
                    throw $this->slugTaken();
                }
                $store = new Store($data + ['organization_id' => $org->id]);
                $store->id = $id;
                $store->save();
                if ($logo !== null) {
                    $this->saveBranding($store, $logo);
                }
                app(PlatformAudit::class)->record('stores.created', $store, after: $store->only(['name', 'slug', 'organization_id']));
                $resources->save('subscriptions', [
                    'store_id' => $store->id,
                    'plan_id' => $plan->id,
                    'status' => 'active',
                    'starts_at' => now($store->timezone)->toDateString(),
                ], null);

                return $operations->queueOrganizationProvision($store->id, 'organization:'.$store->id, $context->user->id);
            });
        } catch (UniqueConstraintViolationException $error) {
            if (Store::where('slug', $data['slug'])->exists()) {
                throw $this->slugTaken();
            }
            throw $error;
        }

        return response()->json(['store_id' => $run->store_id, 'provision_status' => $run->status], 202);
    }

    public function update(string $organization, string $store, Request $request, PlatformApiContext $context)
    {
        $this->requireOwner($context, $organization)->stores()->findOrFail($store);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'timezone' => 'required|timezone',
            'currency' => 'required|in:ILS,USD,JOD',
        ] + $this->contactRules('required'));
        $logo = $this->takeLogo($data);

        return app(StoreOperationLock::class)->run($store, function () use ($organization, $store, $context, $data, $logo) {
            return DB::connection('platform')->transaction(function () use ($organization, $store, $context, $data, $logo) {
                $record = $this->requireOwner($context, $organization, lock: true)->stores()->lockForUpdate()->findOrFail($store);
                $before = $record->only(array_keys($data));
                $record->fill($data)->save();
                if ($logo !== null || $record->wasChanged('name')) {
                    $this->saveBranding($record, $logo);
                }
                app(PlatformAudit::class)->record('stores.profile_updated', $record, $before, $data + ['photo_updated' => $logo !== null]);

                return response()->json(['status' => 'success']);
            });
        });
    }

    private function contactRules(string $presence = 'nullable'): array
    {
        return [
            'contact_phone' => [$presence, 'regex:/^\+?[0-9][0-9 ()-]{5,30}$/D'],
            'contact_email' => $presence.'|email|max:255',
            'logo_base64' => 'nullable|string|max:262144',
        ];
    }

    private function takeLogo(array &$data): ?string
    {
        $raw = $data['logo_base64'] ?? null;
        unset($data['logo_base64']);

        return $raw === null ? null : app(Branding::class)->raster($raw);
    }

    private function saveBranding(Store $store, ?string $logo): void
    {
        $brand = StoreBranding::where('store_id', $store->id)->lockForUpdate()->first();
        if (! $brand && $logo === null) {
            return;
        }
        $brand ??= new StoreBranding(['store_id' => $store->id, 'primary_color' => Branding::PRIMARY,
            'secondary_color' => Branding::SECONDARY, 'version' => 0]);
        if (! $brand->exists || $store->wasChanged('name')) {
            $brand->display_name = mb_substr($store->name, 0, 100);
        }
        if ($logo !== null) {
            $brand->customized = true;
            $brand->logo_base64 = $logo;
        }
        if ($brand->isDirty()) {
            $brand->version = (int) $brand->version + 1;
            $brand->save();
        }
    }

    public function retry(string $organization, string $store, PlatformApiContext $context, TenantOperations $operations)
    {
        $org = $this->requireOwner($context, $organization);
        $this->provisionRun($org->stores()->findOrFail($store), $context)->firstOrFail();

        return app(StoreOperationLock::class)->run($store, function () use ($organization, $store, $context, $operations) {
            return DB::connection('platform')->transaction(function () use ($organization, $store, $context, $operations) {
                $org = $this->requireOwner($context, $organization, lock: true);
                $record = $org->stores()->findOrFail($store);
                $run = $this->provisionRun($record, $context)->firstOrFail();
                if (! $operations->canQueueOrganizationProvision()) {
                    throw new TenantAccessDenied('organization_provisioner_unavailable', 409);
                }
                $run = $operations->queueOrganizationProvision($store, $run->idempotency_key, $context->user->id);

                return response()->json(['store_id' => $store, 'provision_status' => $run->status], 202);
            });
        });
    }

    private function provisionRun(Store $store, PlatformApiContext $context): Builder
    {
        return TenantOperationRun::where('store_id', $store->id)->where('kind', 'provision')
            ->where('idempotency_key', 'organization:'.$store->id)->where('owner_id', $context->user->id);
    }

    private function requireOwner(PlatformApiContext $context, string $id, bool $lock = false): Organization
    {
        $org = self::ownedBy($context->user)->whereKey($id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $org) {
            throw new TenantAccessDenied('organization_owner_required');
        }

        return $org;
    }

    private function slugTaken(): ValidationException
    {
        return ValidationException::withMessages(['slug' => 'رابط المحل مستخدم. اختر رابطًا آخر.']);
    }
}
