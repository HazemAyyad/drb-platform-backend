<?php

namespace App\Services\Platform;

use App\Models\Platform\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SupermarketReport
{
    public function build(Store $store): array
    {
        $today = now($store->timezone)->startOfDay();
        $week = [];
        for ($offset = 6; $offset >= 0; $offset--) {
            $date = $today->copy()->subDays($offset)->toDateString();
            $week[$date] = ['day' => $date, 'net_minor' => 0, 'refund_minor' => 0];
        }
        $from = $today->copy()->subDays(6)->utc();
        $until = $today->copy()->addDay()->utc();
        $key = fn ($time) => Carbon::parse($time)->setTimezone($store->timezone)->toDateString();
        $date = $today->toDateString();
        $known = Schema::hasColumn('market_sale_lines', 'cost_minor');
        $profit = 0;
        $shifts = [];
        $items = [];
        $count = 0;
        $sales = DB::table('market_sales')->where('created_at', '>=', $from)->where('created_at', '<', $until);
        foreach ($sales->orderBy('id')->cursor() as $sale) {
            $day = $key($sale->created_at);
            if (! isset($week[$day])) {
                continue;
            }
            $week[$day]['net_minor'] += $sale->total_minor;
            if ($day !== $date) {
                continue;
            }
            $count++;
            $shifts[$sale->shift_id] ??= ['id' => $sale->shift_id, 'sales' => 0, 'total_minor' => 0];
            $shifts[$sale->shift_id]['sales']++;
            $shifts[$sale->shift_id]['total_minor'] += $sale->total_minor;
            $profit += $sale->total_minor;
        }
        $lines = DB::table('market_sale_lines')->join('market_sales', 'market_sales.id', '=', 'market_sale_lines.sale_id')
            ->where('market_sales.created_at', '>=', $today->copy()->utc())
            ->where('market_sales.created_at', '<', $until)->select('market_sale_lines.*');
        foreach ($lines->cursor() as $line) {
            $items[$line->product_id] ??= ['name' => $line->name, 'quantity' => 0];
            $items[$line->product_id]['quantity'] += $line->quantity;
            if (($line->cost_minor ?? null) === null) {
                $known = false;
            } else {
                $profit -= $line->cost_minor * $line->quantity;
            }
        }

        $returns = DB::table('market_returns')->where('updated_at', '>=', $from);
        foreach ($returns->orderBy('id')->cursor() as $current) {
            $versions = DB::table('market_return_revisions')->where('return_id', $current->id)
                ->orderBy('revision')->pluck('snapshot')->map(fn ($snapshot) => json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR));
            $versions->push(array_replace((array) $current, [
                'lines' => json_decode($current->lines, true, flags: JSON_THROW_ON_ERROR),
                'payments' => json_decode($current->payments, true, flags: JSON_THROW_ON_ERROR),
            ]));
            $saleLines = DB::table('market_sale_lines')->where('sale_id', $current->sale_id)->get()->keyBy('id');
            $previousValue = 0;
            $previousRestockCost = 0;
            $previousCostKnown = true;
            foreach ($versions as $version) {
                $day = $key($version['updated_at']);
                $value = array_sum($version['payments']);
                $restockCost = 0;
                $costKnown = true;
                foreach ($version['lines'] as $row) {
                    if (! $row['restock']) {
                        continue;
                    }
                    $unitCost = $saleLines->get($row['line_id'])->cost_minor ?? null;
                    if ($unitCost === null) {
                        $costKnown = false;
                    }
                    $restockCost += ($unitCost ?? 0) * $row['quantity'];
                }
                $delta = $value - $previousValue;
                if (isset($week[$day])) {
                    $week[$day]['net_minor'] -= $delta;
                    $week[$day]['refund_minor'] += $delta;
                }
                if ($day === $date) {
                    $known = $known && $costKnown && $previousCostKnown;
                    $profit -= $delta - ($restockCost - $previousRestockCost);
                }
                $previousValue = $value;
                $previousRestockCost = $restockCost;
                $previousCostKnown = $costKnown;
            }
        }
        usort($items, fn ($a, $b) => $b['quantity'] <=> $a['quantity']);
        $lowStock = DB::table('market_products')->where('balance', '<', 5);
        $alerts = (clone $lowStock)->orderBy('balance')->limit(8)->get(['name', 'balance']);

        return [
            'currency' => $store->currency, 'week' => array_values($week), 'top' => array_slice($items, 0, 5),
            'profit_minor' => $known && $count > 0 ? $profit : null, 'sales' => $count,
            'alerts' => $alerts, 'low_stock' => $lowStock->count(), 'held' => DB::table('market_holds')->count(),
            'shifts' => array_values($shifts),
            'recent' => DB::table('market_sales')->orderByDesc('id')->limit(4)->get(['id', 'total_minor']),
        ];
    }
}
