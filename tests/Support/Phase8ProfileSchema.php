<?php

namespace Tests\Support;

use PDO;

final class Phase8ProfileSchema
{
    public static function create(PDO $db): void
    {
        foreach ($db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
            if ($database['file'] !== '') {
                throw new \LogicException('Only SQLite RAM is allowed.');
            }
        }
        $db->exec('CREATE TABLE partner_addresses (id INTEGER PRIMARY KEY, addressable_type TEXT, addressable_id INTEGER, label TEXT, city_id INTEGER, shiply_city_id INTEGER, shiply_village_id INTEGER, shiply_city_name TEXT, shiply_village_name TEXT, shiply_mode TEXT, street_address TEXT, phone TEXT, latitude REAL, longitude REAL, delivery_notes TEXT, is_default INTEGER DEFAULT 0, created_by INTEGER, updated_by INTEGER, deleted_at TEXT, created_at TEXT, updated_at TEXT)');
    }
}
