<?php

namespace App\Services\Storefront;

use App\Http\Controllers\Platform\PublicStoreController;
use App\Models\OnlineStore\OnlineStoreCategory;
use App\Models\OnlineStore\OnlineStoreListing;
use App\Models\OnlineStore\OnlineStorePromotion;
use App\Models\Platform\Store;
use App\Models\SalesOrder;
use App\Models\SupportConversation;
use App\Models\User;
use App\Services\OnlineStore\StoreCatalogQuery;
use App\Services\OnlineStore\StoreIdentityService;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Only a validated local destination, never the notification's arbitrary data. */
final class CustomerNotificationDestination
{
    public function resolve(array $data, Store $store, User $actor): ?array
    {
        foreach (['store_uuid' => $store->id, 'store_id' => $store->id, 'organization_id' => $store->organization_id] as $key => $expected) {
            if (isset($data[$key]) && $data[$key] !== $expected) {
                return null;
            }
        }
        $type = $data['destination_type'] ?? null;
        if ($type === 'home') {
            return ['destination_type' => 'home'];
        }
        if ($type === 'url') {
            $url = $data['destination_url'] ?? null;

            return StorefrontEngagement::safeUrl($url) && strlen($url) <= 2048 ? ['destination_type' => 'url', 'destination_url' => $url] : null;
        }
        $rawId = $data['destination_id'] ?? null;
        if (! is_int($rawId) && ! is_string($rawId) || ! preg_match('/^[1-9][0-9]{0,14}$/D', (string) $rawId)) {
            return null;
        }
        $id = (int) $rawId;
        if (in_array($type, ['listing', 'product'], true)) {
            if ($type === 'product') {
                $id = (int) OnlineStoreListing::query()->where('product_id', $id)->where('status', 'published')->where('readiness_state', 'complete')->orderBy('id')->value('id');
            }
            if (! $id) {
                return null;
            }
            try {
                app(PublicStoreController::class)->linkProduct($store, $id, app(StoreCatalogQuery::class), app(CustomerAccountContext::class)->priceContext());
            } catch (HttpException $error) {
                if ($error->getStatusCode() !== 404) {
                    throw $error;
                }

                return null;
            }

            return ['destination_type' => 'listing', 'destination_id' => $id];
        }
        if ($type === 'category') {
            return OnlineStoreCategory::query()->whereKey($id)->where('is_active', true)->exists() ? ['destination_type' => 'category', 'destination_id' => $id] : null;
        }
        if ($type === 'promotion') {
            $context = app(CustomerAccountContext::class)->priceContext();

            return OnlineStorePromotion::query()->whereKey($id)->where('is_active', true)->whereIn('applies_to', [$context, 'both'])
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now('UTC')))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now('UTC')))->exists() ? ['destination_type' => 'promotion', 'destination_id' => $id] : null;
        }
        if ($type === 'order') {
            if (! config('platform.storefront_orders_enabled')) {
                return null;
            }
            $link = app(StoreIdentityService::class)->activeLink($actor, app(CustomerAccountContext::class)->roleFor($actor));

            return SalesOrder::query()->whereKey($id)->where('origin', SalesOrder::ORIGIN_STORE)->where('origin_user_id', $actor->id)
                ->where('partner_type', $link->role)->where('partner_id', $link->party()->id)->exists() ? ['destination_type' => 'order', 'destination_id' => $id] : null;
        }
        if ($type === 'support_conversation') {
            return config('platform.storefront_support_enabled') && SupportConversation::query()->whereKey($id)->where('source', SupportConversation::SOURCE_ONLINE_STORE)
                ->where('requester_user_id', $actor->id)->exists() ? ['destination_type' => 'support_conversation', 'destination_id' => $id] : null;
        }

        return null;
    }
}
