<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\API\Store\StoreBaseController;
use App\Models\OnlineStore\OnlineStoreReview;
use App\Models\Product;
use App\Models\User;
use App\Services\OnlineStore\OnlineStoreReviewService;
use App\Services\OnlineStore\StorefrontCatalogService;
use App\Services\OnlineStore\StoreIdentityService;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Explicit public/owner projections. GET never refreshes or persists purchase badges. */
final class ProductReviewsController extends StoreBaseController
{
    private function product(int $listing): int
    {
        $catalog = app(StorefrontCatalogService::class);
        $row = $catalog->eligible($catalog->eligibleQuery()->whereKey($listing))->first();
        abort_unless($row, 404);

        return (int) $row->product_id;
    }

    private function fields(Request $request, array $rules): array
    {
        abort_if(array_diff(array_keys($request->all()), [...array_keys($rules), 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);

        return $request->validate($rules);
    }

    private function payload(OnlineStoreReview $row, bool $owner = false): array
    {
        $data = ['id' => (int) $row->id, 'product_id' => (int) $row->product_id, 'rating' => (int) $row->rating,
            'comment' => $row->comment, 'status' => $row->status,
            'is_verified_purchase' => app(OnlineStoreReviewService::class)->hasCurrentPurchaseEvidence($row),
            'created_at' => $row->created_at?->toIso8601String(), 'updated_at' => $row->updated_at?->toIso8601String()];
        if ($owner) {
            $data['revision'] = $this->revision($row);
        } else {
            $data['userName'] = (string) ($row->user?->name ?? '');
        }

        return $data;
    }

    private function revision(OnlineStoreReview $row): string
    {
        return hash('sha256', json_encode([$row->id, $row->product_id, $row->status, $row->rating, $row->comment, $row->getRawOriginal('updated_at')], JSON_THROW_ON_ERROR));
    }

    public function published(Request $request, string $slug, int $listing, PublicStoreRead $read)
    {
        return $read->run($request, $slug, function ($store) use ($request, $listing) {
            abort_unless(config('platform.storefront_reviews_enabled'), 503);
            $data = $this->fields($request, ['before_id' => 'nullable|integer|min:1']);
            $product = $this->product($listing);
            $rows = OnlineStoreReview::query()->published()->where('product_id', $product)
                ->when(isset($data['before_id']), fn ($q) => $q->where('id', '<', $data['before_id']))
                ->with('user')->orderByDesc('id')->limit(21)->get();
            $more = $rows->count() > 20;
            $rows = $rows->take(20);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'source_listing_id' => $listing, 'source_product_id' => $product,
                'rows' => $rows->map(fn ($row) => $this->payload($row))->values(),
                'next_before_id' => $more ? (int) $rows->last()->id : null]);
        });
    }

    public function customer(Request $request, string $slug, int $listing, StorefrontAccess $access, CustomerSessions $sessions, ?int $review = null)
    {
        if (! CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID'))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }

        return $access->run($request, $slug, function ($store) use ($request, $listing, $review, $sessions) {
            abort_unless(config('platform.storefront_reviews_enabled'), 503);
            $actor = User::query()->findOrFail($sessions->current($request, $store)['user']['id']);
            $link = app(StoreIdentityService::class)->activeLink($actor, 'customer');
            $product = $this->product($listing);
            $owned = fn () => OnlineStoreReview::query()->where('user_id', $actor->id)->where('customer_id', $link->customer_id)->where('product_id', $product);
            $envelope = ['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'user_id' => (int) $actor->id,
                'source_listing_id' => $listing, 'source_product_id' => $product];
            if ($request->isMethod('get')) {
                $this->fields($request, []);
                $row = $owned()->orderByDesc('id')->first();

                return response()->json($envelope + ['review' => $row ? $this->payload($row, true) : null]);
            }
            $data = $this->fields($request, ['rating' => 'required|integer|min:1|max:5', 'comment' => 'nullable|string|max:5000',
                'client_request_id' => 'required|uuid', ...($review ? ['revision' => 'required|string|regex:/^[0-9a-f]{64}$/D'] : [])]);
            $comment = trim($data['comment'] ?? '');
            $data['comment'] = $comment === '' ? null : $comment;
            $data['rating'] = (int) $data['rating'];
            $key = ['store_uuid' => $store->id, 'user_id' => $actor->id, 'client_request_id' => strtolower($data['client_request_id'])];
            $hash = hash('sha256', json_encode([$listing, $product, $review, $data['rating'], $data['comment'], $data['revision'] ?? null], JSON_THROW_ON_ERROR));
            $receipt = DB::table('online_store_customer_review_requests')->where($key)->first();
            if ($receipt) {
                abort_unless(hash_equals($receipt->fingerprint, $hash), 409);
                $row = $owned()->findOrFail($receipt->online_store_review_id);

                return response()->json($envelope + ['review' => $this->payload($row, true), 'client_request_id' => $key['client_request_id'], 'replayed' => true]);
            }
            $service = app(OnlineStoreReviewService::class);
            if ($review) {
                $row = $owned()->lockForUpdate()->findOrFail($review);
                abort_unless($row->status === OnlineStoreReview::STATUS_PENDING && hash_equals($this->revision($row), $data['revision']), 409);
                $row = $service->updateOwned($actor, $review, $data);
            } else {
                // A pending form is edited instead of duplicating it after a restart.
                abort_if($owned()->where('status', OnlineStoreReview::STATUS_PENDING)->exists(), 409);
                $row = $service->submit($actor, Product::query()->findOrFail($product), $data);
            }
            DB::table('online_store_customer_review_requests')->insert($key + ['fingerprint' => $hash,
                'online_store_review_id' => $row->id, 'created_at' => now(), 'updated_at' => now()]);

            return response()->json($envelope + ['review' => $this->payload($row, true), 'client_request_id' => $key['client_request_id'], 'replayed' => false], $review ? 200 : 201);
        }, customer: true, write: ! $request->isMethod('get'));
    }
}
