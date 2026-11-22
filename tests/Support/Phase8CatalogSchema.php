<?php

namespace Tests\Support;

use PDO;

/** Synthetic catalog-contract subset, only loaded into named SQLite RAM. */
final class Phase8CatalogSchema
{
    public static function create(PDO $db, string $label, string $store): void
    {
        $db->sqliteCreateFunction('GREATEST', fn (...$args) => in_array(null, $args, true) ? null : max($args));
        $db->sqliteCreateFunction('LEAST', fn (...$args) => in_array(null, $args, true) ? null : min($args));
        $db->sqliteCreateFunction('CHAR_LENGTH', fn ($value) => mb_strlen((string) $value));
        $db->sqliteCreateFunction('JSON_UNQUOTE', fn ($value) => $value);
        $db->sqliteCreateFunction('JSON_TYPE', fn ($value) => is_string($value) ? 'STRING' : (is_numeric($value) ? 'INTEGER' : null));
        $tables = [
            'products' => 'id INTEGER PRIMARY KEY, nameAr TEXT, nameEng TEXT, nameAbree TEXT, descriptionAr TEXT, descriptionEng TEXT, descriptionAbree TEXT, normailPrice REAL, wholesalePrice REAL, stock INTEGER, product_code TEXT, is_sale_blocked INTEGER DEFAULT 0, isShow INTEGER DEFAULT 1, isMoreSales INTEGER DEFAULT 0, model TEXT, manufactureYear INTEGER, deleted_at TEXT, created_at TEXT, updated_at TEXT',
            'sizes' => 'id INTEGER PRIMARY KEY, itemId INTEGER, size TEXT, description TEXT, discount REAL',
            'size_colors' => 'id INTEGER PRIMARY KEY, sizeId INTEGER, colorAr TEXT, colorEn TEXT, colorAbbr TEXT, normailPrice REAL, wholesalePrice REAL, stock INTEGER, image_url TEXT, discount REAL',
            'online_store_listings' => "id INTEGER PRIMARY KEY, product_id INTEGER, status TEXT, readiness_state TEXT, name_translations TEXT DEFAULT '{}', description_translations TEXT DEFAULT '{}', badge_translations TEXT, detail_presentation TEXT, is_new INTEGER DEFAULT 0, is_featured INTEGER DEFAULT 0, show_on_home INTEGER DEFAULT 1, show_as_offer INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0, online_stock_limit INTEGER, view_count INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT",
            'online_store_reviews' => 'id INTEGER PRIMARY KEY, product_id INTEGER, status TEXT, rating INTEGER',
            'online_store_categories' => 'id INTEGER PRIMARY KEY, parent_id INTEGER, is_active INTEGER, sort_order INTEGER DEFAULT 0, name_translations TEXT, description_translations TEXT, image_path TEXT',
            'online_store_category_listing' => 'online_store_listing_id INTEGER, online_store_category_id INTEGER',
            'online_store_media_presentations' => 'id INTEGER PRIMARY KEY, online_store_listing_id INTEGER, source_type TEXT, source_id INTEGER, store_media_path TEXT, media_metadata TEXT, is_main INTEGER, is_visible INTEGER, sort_order INTEGER DEFAULT 0',
            'normal_image_products' => 'id INTEGER PRIMARY KEY, itemId INTEGER, imageUrl TEXT',
            'view_image_products' => 'id INTEGER PRIMARY KEY, itemId INTEGER, imageUrl TEXT',
            'image3d_products' => 'id INTEGER PRIMARY KEY, itemId INTEGER, imageUrl TEXT',
            'online_store_promotions' => 'id INTEGER PRIMARY KEY, name TEXT, is_active INTEGER, applies_to TEXT, scope TEXT, discount_type TEXT, discount_value REAL, priority INTEGER, starts_at TEXT, ends_at TEXT',
            'online_store_promotion_targets' => 'id INTEGER PRIMARY KEY, promotion_id INTEGER, target_type TEXT, target_id INTEGER',
            'sales_orders' => 'id INTEGER PRIMARY KEY, reserves_stock INTEGER, status TEXT',
            'sales_order_items' => 'id INTEGER PRIMARY KEY, sales_order_id INTEGER, product_id INTEGER, size_color_id INTEGER, is_hidden INTEGER, reserved_qty INTEGER, quantity INTEGER, dispatched_qty INTEGER DEFAULT 0',
            'online_store_settings' => "id INTEGER PRIMARY KEY, store_enabled INTEGER DEFAULT 1, maintenance_mode INTEGER DEFAULT 0, checkout_enabled INTEGER DEFAULT 1, cod_enabled INTEGER DEFAULT 1, guest_browsing_enabled INTEGER DEFAULT 1, enabled_languages TEXT DEFAULT '[\"ar\"]', support_phone TEXT, minimum_order REAL DEFAULT 0",
        ];
        foreach ($tables as $name => $columns) {
            $db->exec("CREATE TABLE {$name} ({$columns})");
        }
        $insert = $db->prepare('INSERT INTO products (id,nameAr,nameEng,nameAbree,descriptionAr,normailPrice,wholesalePrice,stock,product_code) VALUES (1,?,?,?,?,?,?,?,?)');
        $insert->execute([$label, $label, $label, 'Public description', $label === 'Store A product' ? 100 : 220, 13, 7, 'TEST1']);
        $db->exec("INSERT INTO online_store_listings(id,product_id,status,readiness_state) VALUES(1,1,'published','complete')");
        $insert = $db->prepare('INSERT INTO online_store_categories(id,is_active,name_translations) VALUES(1,1,?)');
        $insert->execute([json_encode(['ar' => $label.' category'])]);
        $db->exec('INSERT INTO online_store_category_listing VALUES(1,1)');
        $insert = $db->prepare("INSERT INTO online_store_media_presentations(id,online_store_listing_id,source_type,store_media_path,is_main,is_visible) VALUES(1,1,'store_specific',?,1,1)");
        $insert->execute(['tenants/'.$store.'/public/product.jpg']);
        $db->exec('INSERT INTO online_store_settings(id) VALUES(1)');
    }
}
