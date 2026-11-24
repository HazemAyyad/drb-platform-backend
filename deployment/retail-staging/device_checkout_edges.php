<?php

declare(strict_types=1);

namespace RetailStaging;

use Illuminate\Database\Connection;

function checkoutEdgeState(Connection $db): array
{
    $product = $db->table('products')->where('id', 1)->first(['normailPrice', 'stock']);
    $listing = $db->table('online_store_listings')->where('id', 1)->first(['status']);
    $settings = $db->table('online_store_settings')->where('id', 1)->first(['maintenance_mode']);
    uiAssert($product !== null && $listing !== null && $settings !== null, 'edge_rows_missing');

    return ['price' => (string) $product->normailPrice, 'stock' => (int) $product->stock,
        'status' => (string) $listing->status, 'maintenance' => (int) $settings->maintenance_mode];
}

function checkoutEdgeExpected(array $base, string $scenario): array
{
    return match ($scenario) {
        'price' => array_replace($base, ['price' => (string) ((float) $base['price'] + 7)]),
        'stock' => array_replace($base, ['stock' => 0]),
        'hidden' => array_replace($base, ['status' => 'draft']),
        'maintenance' => array_replace($base, ['maintenance' => 1]),
        'restore' => $base,
        default => throw new UiFixtureFailure('invalid_edge_scenario'),
    };
}

function checkoutEdgeMatches(array $left, array $right): bool
{
    return (float) $left['price'] === (float) $right['price'] && $left['stock'] === $right['stock']
        && $left['status'] === $right['status'] && $left['maintenance'] === $right['maintenance'];
}

function checkoutEdgeApply(Connection $db, array $base, string $scenario): array
{
    $expected = checkoutEdgeExpected($base, $scenario);

    return $db->transaction(function () use ($db, $base, $scenario, $expected) {
        foreach (['products', 'online_store_listings', 'online_store_settings'] as $table) {
            $db->table($table)->where('id', 1)->lockForUpdate()->first();
        }
        $current = checkoutEdgeState($db);
        $valid = checkoutEdgeMatches($current, $base);
        if ($scenario === 'restore') {
            foreach (['price', 'stock', 'hidden', 'maintenance'] as $previous) {
                $valid = $valid || checkoutEdgeMatches($current, checkoutEdgeExpected($base, $previous));
            }
        }
        uiAssert($valid, 'edge_state_changed');
        $db->table('products')->where('id', 1)->update(['normailPrice' => $expected['price'], 'stock' => $expected['stock']]);
        $db->table('online_store_listings')->where('id', 1)->update(['status' => $expected['status']]);
        $db->table('online_store_settings')->where('id', 1)->update(['maintenance_mode' => $expected['maintenance']]);
        $after = checkoutEdgeState($db);
        uiAssert(checkoutEdgeMatches($after, $expected), 'edge_write_mismatch');

        return $after;
    });
}
