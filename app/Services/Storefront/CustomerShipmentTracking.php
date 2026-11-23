<?php

namespace App\Services\Storefront;

use App\Models\SalesOrder;
use App\Models\SalesOrderDelivery;
use App\Models\SalesOrderShiplyEvent;
use Illuminate\Support\Facades\Schema;

/** Public customer fields only; never carrier credentials, staff notes or financial data. */
final class CustomerShipmentTracking
{
    public function forOrder(SalesOrder $order): ?array
    {
        if (! config('platform.storefront_shipping_enabled')) {
            return null;
        }
        $empty = ['state' => 'awaiting_dispatch', 'carrier' => null, 'number' => null, 'current_status' => 'unknown', 'events' => [], 'updated_at' => null];
        if (! Schema::hasTable('sales_order_deliveries') || ! Schema::hasTable('sales_order_shiply_events')) {
            return array_replace($empty, ['state' => 'unavailable']);
        }
        $delivery = SalesOrderDelivery::where('sales_order_id', $order->id)->latest('id')->first();
        if (! $delivery) {
            return $empty;
        }
        $number = trim((string) ($delivery->shiply_parcel_code ?: $delivery->tracking_number));
        if ($number === '' || mb_strlen($number) > 100 || preg_match('/[\x00-\x1f\x7f]/', $number)) {
            return array_replace($empty, ['state' => 'unavailable']);
        }
        $shiply = trim((string) $delivery->shiply_parcel_code) !== '';
        if ($shiply && ! in_array($delivery->shiply_mode, ['test', 'live'], true)) {
            return array_replace($empty, ['state' => 'unavailable']);
        }
        $events = $shiply ? SalesOrderShiplyEvent::where('sales_order_id', $order->id)->where('parcel_code', $delivery->shiply_parcel_code)
            ->where('shiply_mode', $delivery->shiply_mode)->orderByDesc('occurred_at')->orderByDesc('id')->limit(100)->get()->reverse()->values() : collect();
        $statusMap = array_flip(config('shiply.parcel_status', []));
        $rows = $events->filter(fn ($event) => $event->occurred_at !== null)->map(fn ($event) => [
            'status' => (string) ($statusMap[(int) $event->parcel_status_id] ?? 'unknown'), 'at' => $event->occurred_at->toIso8601String(),
        ])->values()->all();
        $last = $rows === [] ? null : $rows[array_key_last($rows)];
        $status = $last['status'] ?? 'unknown';

        return ['state' => $last === null ? 'awaiting_updates' : match ($status) {
            'delivered' => 'delivered','returned' => 'returned','unknown' => 'unknown',default => 'in_transit'
        },
            'carrier' => $shiply ? 'Shiply' : mb_substr((string) $delivery->delivery_company_name, 0, 100), 'number' => $number,
            'current_status' => $status, 'events' => $rows, 'updated_at' => $last['at'] ?? null];
    }
}
