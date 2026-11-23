<?php

namespace App\Services\Storefront;

use App\Models\City;
use App\Models\Customer;
use App\Models\PartnerAddress;
use App\Models\Platform\Store;
use App\Models\Seller;
use App\Models\User;
use App\Services\OnlineStore\OnlineStoreAuditService;
use App\Services\OnlineStore\StoreIdentityService;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Customer account/contact data; never edits the financial Customer master. */
final class CustomerProfile
{
    private function fields(User $actor): array
    {
        return ['name' => (string) $actor->name, 'email' => mb_strtolower((string) $actor->email), 'phone' => (string) $actor->phone,
            'sub_phone' => $actor->sub_phone];
    }

    private function digest(array $fields): string
    {
        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    public function snapshot(User $actor): array
    {
        $fields = $this->fields($actor);
        $default = $this->owned($actor)->where('is_default', true)->first();
        $legacy = app(CustomerAccountContext::class)->roleFor($actor) === 'customer' && ! app(CustomerAccountContext::class)->approvedWholesale();
        $cityId = $default?->city_id ?? ($legacy && is_numeric($actor->city) ? (int) $actor->city : null);
        $city = $cityId ? City::find($cityId) : null;

        return ['user' => app(CustomerSessions::class)->user($actor),
            'profile' => ['id' => (int) $actor->id, ...$fields, 'revision' => $this->digest($fields),
                'address' => $default?->street_address ?? ($legacy ? $actor->address : null), 'city_name' => $city?->name_ar ?: $city?->name_en,
                'city_id' => $city ? (int) $city->id : null],
            'addresses' => $this->addresses($actor),
            'cities' => app(CustomerDelivery::class)->cities()];
    }

    public function updateProfile(Store $store, User $actor, int $sessionId, array $data): array
    {
        $actor = User::lockForUpdate()->findOrFail($actor->id);
        $current = $this->fields($actor);
        $fields = array_replace($current, array_intersect_key($data, array_flip(['name', 'email', 'phone', 'sub_phone'])));
        if ($fields === $current) {
            return $this->snapshot($actor);
        }
        $this->requireRevision($data['revision'], $this->digest($current));
        $emailChanged = $fields['email'] !== $current['email'];
        if ($emailChanged) {
            if (! Hash::check($data['current_password'] ?? '', $actor->password)) {
                throw ValidationException::withMessages(['current_password' => ['Confirm the current account password.']]);
            }
            if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$fields['email']])->where('id', '<>', $actor->id)->exists()) {
                throw ValidationException::withMessages(['email' => ['This email is unavailable.']]);
            }
            $actor->email_verified_at = null;
        }
        $actor->forceFill($fields)->save();
        if ($emailChanged) {
            DB::table('online_store_customer_sessions')->where('store_uuid', $store->id)->where('user_id', $actor->id)->where('id', '<>', $sessionId)->delete();
        }
        $this->audit($actor, 'updated', 'customer_profile', (int) $actor->id,
            ['changed_fields' => array_keys(array_diff_assoc($fields, $current)), 'other_sessions_revoked' => $emailChanged]);

        return $this->snapshot($actor->fresh());
    }

    public function addresses(User $actor): array
    {
        $rows = $this->owned($actor)->orderByDesc('is_default')->orderByDesc('id')->limit(101)->get();
        abort_if($rows->count() > 100, 503);

        return $rows->map(fn ($row) => $this->address($row))->all();
    }

    public function createAddress(Store $store, User $actor, array $data): array
    {
        $requestId = $data['client_request_id'];
        $data = $this->addressInput($data);
        $fingerprint = $this->digest([...$data, 'account_role' => app(CustomerAccountContext::class)->roleFor($actor)]);
        $ledger = DB::table('online_store_customer_address_requests')->where('store_uuid', $store->id)->where('user_id', $actor->id)
            ->where('client_request_id', $requestId)->lockForUpdate()->first();
        if ($ledger) {
            if (! hash_equals($ledger->fingerprint, $fingerprint)) {
                throw new TenantAccessDenied('address_request_changed', 409);
            }
            $row = $this->owned($actor)->withTrashed()->findOrFail($ledger->address_id);

            return $this->snapshot($actor->fresh()) + ['address_id' => (int) $row->id, 'replayed' => true, 'client_request_id' => $requestId];
        }
        $this->validateCity($data['city_id']);
        if ($this->owned($actor)->count() >= 30) {
            throw ValidationException::withMessages(['addresses' => ['At most 30 active addresses are allowed.']]);
        }
        $data['is_default'] = $data['is_default'] || ! $this->owned($actor)->exists();
        if ($data['is_default']) {
            $this->owned($actor)->update(['is_default' => false]);
        }
        $link = app(StoreIdentityService::class)->activeLink($actor, app(CustomerAccountContext::class)->roleFor($actor));
        $row = PartnerAddress::create(['addressable_type' => $link->role === 'customer' ? Customer::class : Seller::class, 'addressable_id' => $link->party()->id,
            ...$data, 'created_by' => $actor->id, 'updated_by' => $actor->id]);
        if ($row->is_default) {
            $this->syncDefault($actor, $row);
        }
        DB::table('online_store_customer_address_requests')->insert(['store_uuid' => $store->id, 'user_id' => $actor->id,
            'client_request_id' => $requestId, 'fingerprint' => $fingerprint, 'address_id' => $row->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($actor, 'created', 'customer_address', (int) $row->id);

        return $this->snapshot($actor->fresh()) + ['address_id' => (int) $row->id, 'replayed' => false, 'client_request_id' => $requestId];
    }

    public function updateAddress(User $actor, int $id, array $data): array
    {
        $row = $this->owned($actor)->lockForUpdate()->findOrFail($id);
        $revision = $data['revision'];
        $data = $this->addressInput($data);
        // There is always one default while active addresses exist.
        $data['is_default'] = $data['is_default'] || $row->is_default;
        $this->validateCity($data['city_id']);
        $data += ['shiply_city_id' => null, 'shiply_village_id' => null, 'shiply_city_name' => null, 'shiply_village_name' => null];
        if ($this->addressFields($row) !== $data) {
            $this->requireRevision($revision, $this->addressRevision($row));
            if ($data['is_default']) {
                $this->owned($actor)->where('id', '<>', $id)->update(['is_default' => false]);
            }
            $row->forceFill([...$data, 'updated_by' => $actor->id])->save();
            if ($row->is_default) {
                $this->syncDefault($actor, $row);
            }
            $this->audit($actor, 'updated', 'customer_address', $id);
        }

        return $this->snapshot($actor->fresh());
    }

    public function makeDefault(User $actor, int $id, string $revision): array
    {
        $row = $this->owned($actor)->lockForUpdate()->findOrFail($id);
        if (! $row->is_default) {
            $this->requireRevision($revision, $this->addressRevision($row));
            $this->owned($actor)->where('id', '<>', $id)->update(['is_default' => false]);
            $row->update(['is_default' => true, 'updated_by' => $actor->id]);
            $this->syncDefault($actor, $row);
            $this->audit($actor, 'updated', 'customer_address', $id);
        }

        return $this->snapshot($actor->fresh());
    }

    public function deleteAddress(User $actor, int $id, string $revision): array
    {
        $row = $this->owned($actor)->withTrashed()->lockForUpdate()->findOrFail($id);
        if (! $row->trashed()) {
            $this->requireRevision($revision, $this->addressRevision($row));
            $wasDefault = $row->is_default;
            $row->delete();
            if ($wasDefault) {
                $replacement = $this->owned($actor)->oldest('id')->first();
                if ($replacement) {
                    $replacement->update(['is_default' => true, 'updated_by' => $actor->id]);
                }
                $this->syncDefault($actor, $replacement);
            }
            $this->audit($actor, 'deleted', 'customer_address', $id);
        }

        return $this->snapshot($actor->fresh());
    }

    public function checkoutAddress(User $actor, int $id, bool $confirming = false): PartnerAddress
    {
        $row = $this->owned($actor)->find($id);
        if (! $row || ! $this->address($row)['usable_for_checkout']) {
            if ($confirming) {
                throw new TenantAccessDenied('checkout_address_changed', 409);
            }
            abort(404);
        }

        return $row;
    }

    public function addressRevision(PartnerAddress $row): string
    {
        return $this->digest(['id' => (int) $row->id, ...$this->addressFields($row)]);
    }

    private function owned(User $actor)
    {
        $link = app(StoreIdentityService::class)->activeLink($actor, app(CustomerAccountContext::class)->roleFor($actor));

        return PartnerAddress::where('addressable_type', $link->role === 'customer' ? Customer::class : Seller::class)->where('addressable_id', $link->party()->id);
    }

    private function addressFields(PartnerAddress $row): array
    {
        return ['label' => (string) $row->label, 'city_id' => $row->city_id === null ? null : (int) $row->city_id,
            'street_address' => (string) $row->street_address, 'phone' => $row->phone, 'is_default' => (bool) $row->is_default,
            'shiply_city_id' => $row->shiply_city_id, 'shiply_village_id' => $row->shiply_village_id,
            'shiply_city_name' => $row->shiply_city_name, 'shiply_village_name' => $row->shiply_village_name, 'shiply_mode' => $row->shiply_mode];
    }

    private function address(PartnerAddress $row): array
    {
        $city = $row->city_id ? City::find($row->city_id) : null;
        $fee = $city?->currentDeliveryFee();
        $destinationValid = false;
        try {
            if ($city) {
                $destination = app(CustomerDelivery::class)->destination((int) $city->id, $row->shiply_city_id === null ? null : (int) $row->shiply_city_id, $row->shiply_village_id === null ? null : (int) $row->shiply_village_id);
                $destinationValid = $destination['shiply_mode'] === $row->shiply_mode;
            }
        } catch (ValidationException) {/* A retired destination remains editable, never silently reassigned. */
        }

        return ['id' => (int) $row->id, 'label' => (string) $row->label, 'street_address' => (string) $row->street_address,
            'phone' => $row->phone, 'city_id' => $city ? (int) $city->id : null,
            'city_name' => $city ? (string) ($city->name_ar ?: $city->name_en) : $row->shiply_city_name,
            'shiply_city_id' => $row->shiply_city_id === null ? null : (int) $row->shiply_city_id, 'shiply_village_id' => $row->shiply_village_id === null ? null : (int) $row->shiply_village_id,
            'shiply_village_name' => $row->shiply_village_name,
            'shiply_mode' => $row->shiply_mode,
            'is_default' => (bool) $row->is_default, 'revision' => $this->addressRevision($row),
            'usable_for_checkout' => $city && $city->is_active && $fee !== null && $fee >= 0 && $destinationValid
                && ($row->phone === null || $row->phone === '' || preg_match('/^\+?[0-9 ()-]{6,32}$/D', $row->phone))
                && mb_strlen(trim((string) $row->street_address)) >= 5];
    }

    private function addressInput(array $data): array
    {
        $destination = app(CustomerDelivery::class)->destination((int) $data['city_id'], isset($data['shiply_city_id']) ? (int) $data['shiply_city_id'] : null, isset($data['shiply_village_id']) ? (int) $data['shiply_village_id'] : null);

        return ['label' => $data['label'], 'city_id' => $destination['city_id'], 'street_address' => $data['street_address'],
            'phone' => $data['phone'] ?? null, 'is_default' => (bool) $data['is_default'],
            'shiply_city_id' => $destination['shiply_city_id'], 'shiply_village_id' => $destination['shiply_village_id'],
            'shiply_city_name' => $destination['shiply_city_name'], 'shiply_village_name' => $destination['shiply_village_name'], 'shiply_mode' => $destination['shiply_mode']];
    }

    private function validateCity(int $id): void
    {
        if (! City::where('is_active', true)->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['city_id' => ['Select an active city.']]);
        }
    }

    private function syncDefault(User $actor, ?PartnerAddress $row): void
    {
        $actor->forceFill(['address' => $row?->street_address, 'city' => $row?->city_id === null ? null : (string) $row->city_id])->save();
    }

    private function requireRevision(string $expected, string $current): void
    {
        if (! hash_equals($current, $expected)) {
            throw new TenantAccessDenied('customer_profile_changed', 409);
        }
    }

    private function audit(User $actor, string $action, string $entity, int $id, array $metadata = []): void
    {
        app(OnlineStoreAuditService::class)->record($actor, $action, $entity, $id, null, $metadata);
    }
}
