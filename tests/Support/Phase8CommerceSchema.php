<?php

namespace Tests\Support;

use PDO;

final class Phase8CommerceSchema
{
    public static function create(PDO $db): void
    {
        foreach ($db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
            if ($database['file'] !== '') {
                throw new \LogicException('Only SQLite RAM is allowed.');
            }
        }
        foreach ([
            'online_store_coupons' => "id INTEGER PRIMARY KEY, code TEXT UNIQUE, discount_type TEXT, discount_value REAL, starts_at TEXT, ends_at TEXT, minimum_order REAL DEFAULT 0, total_usage_limit INTEGER, per_user_usage_limit INTEGER, eligible_account_type TEXT DEFAULT 'customer', applies_to TEXT DEFAULT 'retail', is_active INTEGER DEFAULT 1, scope TEXT DEFAULT 'global', created_by INTEGER, updated_by INTEGER, created_at TEXT, updated_at TEXT",
            'online_store_coupon_targets' => 'id INTEGER PRIMARY KEY, coupon_id INTEGER, target_type TEXT, target_id INTEGER, created_at TEXT, updated_at TEXT',
            'online_store_coupon_redemptions' => "id INTEGER PRIMARY KEY, coupon_id INTEGER, sales_order_id INTEGER UNIQUE, user_id INTEGER, customer_id INTEGER, seller_id INTEGER, discount_amount REAL, pricing_snapshot TEXT, status TEXT DEFAULT 'reserved', applied_at TEXT, released_at TEXT, created_at TEXT, updated_at TEXT",
            'sales_order_settlements' => 'id INTEGER PRIMARY KEY, sales_order_id INTEGER, box_id INTEGER, amount REAL, cash_amount REAL, carrier_fee REAL',
            'sales_order_deliveries' => 'id INTEGER PRIMARY KEY, sales_order_id INTEGER',
            'sales_order_shiply_events' => 'id INTEGER PRIMARY KEY, sales_order_id INTEGER',
            'sales_returns' => 'id INTEGER PRIMARY KEY, return_type TEXT, status TEXT',
            'sales_return_items' => 'id INTEGER PRIMARY KEY, sales_order_item_id INTEGER, sales_return_id INTEGER',
            'debt_transactions' => 'id INTEGER PRIMARY KEY, source TEXT, source_id INTEGER, archived_at TEXT, deleted_at TEXT',
        ] as $table => $columns) {
            $db->exec("CREATE TABLE {$table} ({$columns})");
        }
    }
}
