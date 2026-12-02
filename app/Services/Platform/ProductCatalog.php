<?php

namespace App\Services\Platform;

use App\Models\AppSetting;
use App\Models\Category;
use App\Models\OnlineStore\OnlineStoreCategory;
use App\Models\OnlineStore\OnlineStoreListing;
use App\Models\Product;
use App\Models\User;
use App\Services\OnlineStore\ListingLifecycleService;
use App\Services\OnlineStore\MediaPresentationService;
use App\Services\OnlineStore\OnlineStoreAuditService;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Native selected-store publishing; the old external store is never called. */
final class ProductCatalog
{
    public function sync(Product $product, User $actor, ?Request $request = null, bool $publish = true): array
    {
        $policyFields = ['minimum_sale_quantity', 'retail_enabled', 'wholesale_enabled', 'wholesale_min_quantity', 'wholesale_eligibility'];
        $policy = [];
        if ($request && array_intersect(array_keys($request->all()), $policyFields) !== []) {
            if (app(TenantContext::class)->membership()?->role !== 'owner' || $actor->type !== 'admin') {
                throw new TenantAccessDenied('store_owner_required');
            }
            $policy = $request->validate(['minimum_sale_quantity' => 'sometimes|integer|min:1|max:999',
                'retail_enabled' => 'sometimes|boolean', 'wholesale_enabled' => 'sometimes|boolean',
                'wholesale_min_quantity' => 'sometimes|nullable|integer|min:1|max:999',
                'wholesale_eligibility' => 'sometimes|in:everyone,approved_accounts']);
        }
        $listing = OnlineStoreListing::where('product_id', $product->id)->first();
        if (! $listing) {
            $listing = new OnlineStoreListing(['product_id' => $product->id, 'minimum_sale_quantity' => 1,
                'retail_enabled' => true, 'wholesale_enabled' => false]);
            $listing->forceFill(['status' => 'draft', 'readiness_state' => 'incomplete',
                'created_by' => $actor->id, 'updated_by' => $actor->id])->save();
            app(OnlineStoreAuditService::class)->record($actor, 'created', 'listing', (int) $listing->id,
                null, ['product_id' => $product->id, 'status' => 'draft']);
        }
        if ($policy !== []) {
            $before = $listing->only(array_keys($policy));
            $listing->fill($policy)->forceFill(['updated_by' => $actor->id])->save();
            app(OnlineStoreAuditService::class)->record($actor, 'updated', 'listing', (int) $listing->id,
                $before, $listing->only(array_keys($policy)));
        }
        if ($product->category_id && ($source = Category::find($product->category_id))) {
            $map = 'platform_source_category_'.$source->id;
            $category = OnlineStoreCategory::find((int) AppSetting::get($map, 0));
            if (! $category) {
                $category = OnlineStoreCategory::create(['name_translations' => ['ar' => $source->nameAr,
                    'en' => $source->nameEng ?: $source->nameAr, 'he' => $source->nameAbree ?: $source->nameAr],
                    'is_active' => true, 'show_on_home' => true, 'sort_order' => 0]);
                AppSetting::set($map, (string) $category->id);
            }
            $previousKey = 'platform_source_product_category_'.$product->id;
            $previous = (int) AppSetting::get($previousKey, 0);
            if ($previous && $previous !== (int) $category->id) {
                DB::table('online_store_category_listing')->where('online_store_listing_id', $listing->id)
                    ->where('online_store_category_id', $previous)->delete();
            }
            DB::table('online_store_category_listing')->updateOrInsert(
                ['online_store_listing_id' => $listing->id, 'online_store_category_id' => $category->id],
                ['sort_order' => 0, 'updated_at' => now()]);
            AppSetting::set($previousKey, (string) $category->id);
        }
        $media = app(MediaPresentationService::class);
        foreach ($media->adminPresentation($listing) as $row) {
            if (! $row['source_available'] || (($row['media_metadata']['media_type'] ?? null) === 'video'
                && $row['store_media_path'] !== $product->videoUrl)) {
                $listing->mediaPresentations()->whereKey($row['id'])->delete();
            }
        }
        $listing = $media->initialize($listing, $actor);
        if (! $listing->mediaPresentations->contains(fn ($row) => $row->is_main && $row->is_visible)) {
            $listing->mediaPresentations()->where('is_visible', true)->orderBy('sort_order')->orderBy('id')->first()?->update(['is_main' => true]);
            $listing = $listing->fresh(['product', 'mediaPresentations']);
        }
        $resolved = collect($media->resolved($listing));
        $poster = $resolved->first(fn ($row) => ($row['media_metadata']['media_type'] ?? 'image') !== 'video');
        if ($poster) {
            foreach ($listing->mediaPresentations as $row) {
                if (($row->media_metadata['media_type'] ?? null) === 'video') {
                    $row->update(['media_metadata' => array_merge($row->media_metadata ?? [], ['poster_path' => $poster['path']])]);
                }
            }
        }
        $lifecycle = app(ListingLifecycleService::class);
        $listing = $lifecycle->refresh($listing, $actor);
        if (! $publish) {
            return ['ok' => true, 'skipped' => true, 'local_only' => true];
        }
        if (! $product->isShow) {
            if ($listing->status === 'published') {
                $lifecycle->transition($listing, 'hidden', $actor);
            }

            return ['ok' => true, 'tenant_local' => true, 'published' => false];
        }
        if ($listing->readiness_state !== 'complete' || ! $poster) {
            return ['ok' => false, 'local_only' => true, 'published' => false,
                'media_error' => 'حُفظ المنتج، ويحتاج استكمال بيانات العرض قبل ظهوره في المتجر.'];
        }
        if ($listing->status === 'hidden') {
            $listing = $lifecycle->transition($listing, 'draft', $actor);
        }
        if ($listing->status === 'draft') {
            $listing = $lifecycle->transition($listing, 'ready', $actor);
        }
        if ($listing->status === 'ready') {
            $listing = $lifecycle->transition($listing, 'published', $actor);
        }

        return ['ok' => true, 'tenant_local' => true, 'published' => $listing->status === 'published'];
    }
}
