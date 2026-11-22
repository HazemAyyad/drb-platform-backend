<?php

namespace App\Services\Storefront;

use App\Models\DebtTransaction;
use App\Models\Platform\Store;
use App\Models\SalesOrder;
use App\Models\SalesReturnItem;
use App\Models\User;
use App\Services\OnlineStore\OnlineStoreAuditService;
use App\Services\SalesOrderService;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Only pre-dispatch, cash orders without financial/return/carrier effects are
 * customer-cancellable. The existing service performs reservation/coupon release. */
final class CustomerOrderCancellation
{
    public function state(SalesOrder $order): array
    {
        $denied = ['can_cancel' => false, 'cancellation_revision' => null];
        if (! config('platform.storefront_cancellation_enabled') || ! in_array($order->status, ['unconfirmed', 'confirmed', 'ready', 'postponed'], true) || $order->payment_type !== 'cash') {
            return $denied;
        }
        foreach (['stock_deducted_at', 'financial_posted_at', 'instant_sale_id', 'debt_id', 'payment_box_id', 'delivery_settled_at', 'delivery_settled_box_id', 'archived_at', 'parent_order_id', 'is_debt_collection'] as $field) {
            if ($order->$field) {
                return $denied;
            }
        }
        foreach (['payment_amount', 'customer_debt_balance', 'carrier_receivable_balance', 'delivery_settled_amount'] as $field) {
            if (abs((float) $order->$field) > .0001) {
                return $denied;
            }
        }
        $items = $order->items()->orderBy('id')->get();
        if ($items->isEmpty() || $items->contains(fn ($item) => (int) $item->dispatched_qty > 0 || (int) $item->delivered_qty > 0 || (int) $item->returned_qty > 0) ||
            $order->settlements()->exists() || $order->deliveries()->exists() || $order->shiplyEvents()->exists() ||
            DebtTransaction::active()->where('source', 'sales_order')->where('source_id', $order->id)->exists() ||
            SalesReturnItem::whereHas('salesOrderItem', fn ($q) => $q->where('sales_order_id', $order->id))->whereHas('salesReturn', fn ($q) => $q->where('return_type', 'direct')->where('status', '!=', 'cancelled'))->exists()) {
            return $denied;
        }

        return ['can_cancel' => true, 'cancellation_revision' => hash('sha256', json_encode(['store_uuid' => app(TenantContext::class)->store()->id, 'order' => $order->getAttributes(),
            'items' => $items->map(fn ($item) => $item->getAttributes())->all(), 'last_status_id' => $order->statusLogs()->max('id')], JSON_THROW_ON_ERROR))];
    }

    public function cancel(Store $store, User $actor, SalesOrder $order, array $data): array
    {
        if (! config('platform.storefront_cancellation_enabled')) {
            throw new TenantAccessDenied('customer_cancellation_unavailable', 503);
        }
        $row = DB::table('online_store_customer_cancellations')->where('store_uuid', $store->id)->where('user_id', $actor->id)->where('client_request_id', $data['client_request_id'])->lockForUpdate()->first();
        if ($row) {
            if ((int) $row->sales_order_id !== (int) $order->id || ! hash_equals($row->revision, $data['revision']) || $order->status !== 'canceled') {
                throw new TenantAccessDenied('customer_cancellation_changed', 409);
            }

            return ['canceled' => true, 'replayed' => true];
        }
        $state = $this->state($order);
        if (! $state['can_cancel'] || ! hash_equals($state['cancellation_revision'], $data['revision'])) {
            throw new TenantAccessDenied('customer_cancellation_changed', 409);
        }
        app(SalesOrderService::class)->cancel($actor, (int) $order->id, 'Store customer canceled the order', ['notify_status_change' => false, 'load_details' => false]);
        DB::table('online_store_customer_cancellations')->insert(['store_uuid' => $store->id, 'user_id' => $actor->id, 'sales_order_id' => $order->id, 'client_request_id' => $data['client_request_id'], 'revision' => $data['revision'], 'created_at' => now(), 'updated_at' => now()]);
        app(OnlineStoreAuditService::class)->record($actor, 'updated', 'customer_order', (int) $order->id, null, ['stage' => 'canceled']);

        return ['canceled' => true, 'replayed' => false];
    }
}
