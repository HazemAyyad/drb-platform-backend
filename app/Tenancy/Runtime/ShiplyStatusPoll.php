<?php

namespace App\Tenancy\Runtime;

use App\Models\AppSetting;
use App\Models\Platform\Store;
use App\Models\SalesOrder;
use App\Models\SalesOrderDelivery;
use App\Models\SalesOrderShiplyEvent;
use App\Services\SalesOrderShiplyTrackingService;
use App\Services\ShiplyService;
use App\Tenancy\Operations\OperationFailed;

/** Shared account webhooks stay on the original app; this poll reads own orders. */
final class ShiplyStatusPoll
{
    public function execute(Store $store): void
    {
        $settings = app(IntegrationConnections::class)->require($store->id, 'shiply');
        app(RuntimeScope::class)->run($store, function ($db) use ($settings) {
            // Include historical parcels because their imported IDs belong to this shop.
            // Polling records tracking only. Financial delivery/return stays an explicit
            // staff operation; a status read must not bypass an open till requirement.
            $cursor = (int) AppSetting::get('platform_shiply_poll_cursor', 0);
            $query = SalesOrderDelivery::whereNotNull('shiply_parcel_code')->where('shiply_parcel_code', '!=', '')->where('shiply_mode', $settings['mode']);
            $rows = (clone $query)->where('id', '>', $cursor)->orderBy('id')->limit(20)->get();
            if ($rows->isEmpty()) {
                $rows = $query->orderBy('id')->limit(20)->get();
            }
            foreach ($rows as $delivery) {
                $order = SalesOrder::find($delivery->sales_order_id);
                if (! $order) {
                    continue;
                }
                $result = app(ShiplyService::class)->getParcel($delivery->shiply_parcel_code, $settings['mode']);
                $parcel = is_array($result['parcel'] ?? null) ? $result['parcel'] : $result;
                $code = (string) ($parcel['parcel_code'] ?? '');
                $status = $parcel['parcel_status_id'] ?? $parcel['status_id'] ?? null;
                if ($code !== (string) $delivery->shiply_parcel_code || ! is_numeric($status) || ! in_array((int) $status, array_values(config('shiply.parcel_status', [])), true)) {
                    throw new OperationFailed('shiply_status_identity_changed');
                }
                $db->transaction(function () use ($order, $delivery, $parcel, $status) {
                    $last = SalesOrderShiplyEvent::where('sales_order_id', $order->id)->where('parcel_code', $delivery->shiply_parcel_code)->where('shiply_mode', $delivery->shiply_mode)->latest('id')->first();
                    $position = isset($parcel['parcel_position_id']) ? (int) $parcel['parcel_position_id'] : null;
                    if (! $last || (int) $last->parcel_status_id !== (int) $status || $last->parcel_position_id !== $position) {
                        app(SalesOrderShiplyTrackingService::class)->recordIfNew($order, $delivery->shiply_parcel_code, (int) $status, $position, mb_substr((string) ($parcel['note'] ?? ''), 0, 2000), $delivery->shiply_mode, 'platform_poll');
                    }
                    AppSetting::set('platform_shiply_poll_cursor',(string) $delivery->id);
                });
            }
        });
    }
}
