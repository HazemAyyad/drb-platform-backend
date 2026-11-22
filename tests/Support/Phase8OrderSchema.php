<?php

namespace Tests\Support;

use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use PDO;

/** Schema subset for the real cash checkout/serial/stock services, RAM only. */
final class Phase8OrderSchema
{
    public static function create(PDO $db): void
    {
        foreach ($db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
            if ($database['file'] !== '') {
                throw new \LogicException('Only SQLite RAM is allowed.');
            }
        }
        self::extend($db, 'sales_orders', [...(new SalesOrder)->getFillable(), 'origin', 'origin_user_id', 'client_request_id', 'created_at', 'updated_at']);
        self::extend($db, 'sales_order_items', [...(new SalesOrderItem)->getFillable(), 'created_at', 'updated_at']);
        $db->exec('CREATE UNIQUE INDEX checkout_actor_request_unique ON sales_orders(origin,origin_user_id,client_request_id)');
        foreach ([
            'cities' => 'id INTEGER PRIMARY KEY, name_ar TEXT, name_en TEXT, is_active INTEGER DEFAULT 1, shiply_area_code TEXT, sort_order INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT',
            'city_delivery_fees' => 'id INTEGER PRIMARY KEY, city_id INTEGER, fee REAL, effective_from TEXT, created_at TEXT, updated_at TEXT',
            'document_serials' => 'id INTEGER PRIMARY KEY, year INTEGER, document_type TEXT, last_number INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT, UNIQUE(year,document_type)',
            'sales_order_packages' => 'id INTEGER PRIMARY KEY, sales_order_id INTEGER, package_index INTEGER, status TEXT, customer_delivery_fee REAL, created_at TEXT, updated_at TEXT',
            'sales_order_status_logs' => 'id INTEGER PRIMARY KEY, sales_order_id INTEGER, from_status TEXT, to_status TEXT, note TEXT, user_id INTEGER, created_at TEXT, updated_at TEXT',
            'sales_order_stock_shortages' => 'id INTEGER PRIMARY KEY, sales_order_id INTEGER, status TEXT, created_at TEXT, updated_at TEXT',
            'online_store_promotion_redemptions' => 'id INTEGER PRIMARY KEY, promotion_id INTEGER, sales_order_id INTEGER, user_id INTEGER, customer_id INTEGER, seller_id INTEGER, items_count INTEGER, quantity INTEGER, discount_amount REAL, used_at TEXT, created_at TEXT, updated_at TEXT',
        ] as $table => $columns) {
            $db->exec("CREATE TABLE {$table} ({$columns})");
        }
        $db->exec("INSERT INTO cities(id,name_ar,name_en) VALUES(1,'مدينة تجريبية','Synthetic city')");
        $db->exec("INSERT INTO city_delivery_fees(id,city_id,fee,effective_from) VALUES(1,1,20,'2026-01-01')");
    }

    private static function extend(PDO $db, string $table, array $columns): void
    {
        $existing = array_column($db->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (array_diff(array_unique($columns), $existing) as $column) {
            $numeric = preg_match('/(_id|_qty)$/D', $column) || in_array($column, ['quantity', 'is_debt_collection', 'price_includes_delivery'], true);
            $money = preg_match('/(amount|total|discount|fee|balance|price)$/D', $column);
            $type = $numeric ? 'INTEGER' : ($money ? 'REAL' : 'TEXT');
            $db->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$type);
        }
    }
}
