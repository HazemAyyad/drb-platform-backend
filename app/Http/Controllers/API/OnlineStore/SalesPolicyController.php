<?php

namespace App\Http\Controllers\API\OnlineStore;

use App\Http\Controllers\Controller;
use App\Services\OnlineStore\OnlineStoreAuditService;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** A deliberately small owner contract, independent of unaudited legacy CRUD. */
final class SalesPolicyController extends Controller
{
    private const FIELDS = ['minimum_sale_quantity', 'retail_enabled', 'wholesale_enabled', 'wholesale_min_quantity', 'wholesale_eligibility'];

    private function authorizeOwner(Request $request): TenantContext
    {
        $context = app(TenantContext::class);
        abort_unless(config('platform.mode') === 'platform' && $context->active(), 404);
        abort_unless($context->support() === null && $context->membership()->role === 'owner'
            && $request->user()?->type === 'admin', 403);

        return $context;
    }

    private function version(array $values): string
    {
        return hash('sha256', app(TenantContext::class)->store()->id.'|'.json_encode($values, JSON_THROW_ON_ERROR));
    }

    private function settings(object $row): array
    {
        $values = ['sales_mode' => $row->sales_mode];

        return $values + ['version' => $this->version($values)];
    }

    private function listing(object $row): array
    {
        $values = ['id' => (int) $row->id, 'minimum_sale_quantity' => (int) $row->minimum_sale_quantity,
            'retail_enabled' => (bool) $row->retail_enabled, 'wholesale_enabled' => (bool) $row->wholesale_enabled,
            'wholesale_min_quantity' => $row->wholesale_min_quantity === null ? null : (int) $row->wholesale_min_quantity,
            'wholesale_eligibility' => $row->wholesale_eligibility];

        return $values + ['version' => $this->version($values)];
    }

    public function show(Request $request)
    {
        $context = $this->authorizeOwner($request);
        $query = $request->validate(['page' => 'sometimes|integer|min:1|max:100000', 'q' => 'sometimes|nullable|string|max:100']);
        $page = (int) ($query['page'] ?? 1);
        $rows = DB::table('online_store_listings as l')->join('products as p', 'p.id', '=', 'l.product_id')
            ->whereNull('p.deleted_at')
            ->when(filled($query['q'] ?? null), fn ($builder) => $builder->where(function ($filter) use ($query) {
                $filter->where('p.nameAr', 'like', '%'.$query['q'].'%')->orWhere('p.product_code', 'like', '%'.$query['q'].'%');
            }))->orderBy('l.id')->offset(($page - 1) * 50)->limit(51)
            ->get(['l.*', 'p.nameAr as product_name', 'p.product_code']);
        $settings = DB::table('online_store_settings')->where('id', 1)->first();
        abort_unless($settings, 409, 'sales_policy_not_initialized');

        return response()->json(['store_id' => $context->store()->id, 'data' => [
            'settings' => $this->settings($settings), 'page' => $page, 'has_more' => $rows->count() > 50,
            'listings' => $rows->take(50)->map(fn ($row) => $this->listing($row)
                + ['product_name' => $row->product_name, 'product_code' => (string) $row->product_code])->values(),
        ]])->header('Cache-Control', 'no-store')->header('X-Store-ID', $context->store()->id);
    }

    public function update(Request $request)
    {
        $context = $this->authorizeOwner($request);
        abort_if($request->exists('settings') === $request->exists('listing'), 422, 'Exactly one policy is required.');
        $data = $request->validate([
            'expected_version' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'settings' => 'required_without:listing|array:sales_mode',
            'settings.sales_mode' => 'required_with:settings|in:retail,wholesale,both',
            'listing' => 'required_without:settings|array:id,minimum_sale_quantity,retail_enabled,wholesale_enabled,wholesale_min_quantity,wholesale_eligibility',
            'listing.id' => 'required_with:listing|integer|min:1',
            'listing.minimum_sale_quantity' => 'required_with:listing|integer|min:1|max:999',
            'listing.retail_enabled' => 'required_with:listing|boolean',
            'listing.wholesale_enabled' => 'required_with:listing|boolean',
            'listing.wholesale_min_quantity' => 'present_with:listing|nullable|integer|min:1|max:999',
            'listing.wholesale_eligibility' => 'required_with:listing|in:everyone,approved_accounts',
        ]);
        $saved = DB::transaction(function () use ($data, $request) {
            $isSettings = isset($data['settings']);
            $id = $isSettings ? 1 : (int) $data['listing']['id'];
            $table = $isSettings ? 'online_store_settings' : 'online_store_listings';
            $row = DB::table($table)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            $before = $isSettings ? $this->settings($row) : $this->listing($row);
            abort_unless(hash_equals($before['version'], $data['expected_version']), 409, 'sales_policy_changed');
            $values = $isSettings ? $data['settings'] : array_intersect_key($data['listing'], array_flip(self::FIELDS));
            DB::table($table)->where('id', $id)->update($values + ['updated_at' => now(), 'updated_by' => $request->user()->getKey()]);
            $row = DB::table($table)->where('id', $id)->first();
            $after = $isSettings ? $this->settings($row) : $this->listing($row);
            app(OnlineStoreAuditService::class)->record($request->user(), 'updated', $isSettings ? 'settings' : 'listing', $id, $before, $after);

            return $after;
        });

        return response()->json(['store_id' => $context->store()->id, 'data' => $saved])
            ->header('Cache-Control', 'no-store')->header('X-Store-ID', $context->store()->id);
    }
}
