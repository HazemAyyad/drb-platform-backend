<?php

namespace Tests\Support;

use PDO;

/** Schema subset for existing customer onboarding; synthetic tenant RAM only. */
final class Phase8CustomerSchema
{
    public static function create(PDO $db): void
    {
        foreach ([
            'users' => 'id INTEGER PRIMARY KEY, name TEXT, email TEXT UNIQUE, password TEXT, phone TEXT, sub_phone TEXT, city TEXT, address TEXT, profile_image_path TEXT, type TEXT, is_blocked INTEGER DEFAULT 0, email_verified_at TEXT, last_seen_at TEXT, deleted_at TEXT, remember_token TEXT, fcm_token TEXT, created_at TEXT, updated_at TEXT',
            'customers' => 'id INTEGER PRIMARY KEY, name TEXT, phone TEXT, sub_phone TEXT, address TEXT, type TEXT, is_canceled INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT',
            'sellers' => 'id INTEGER PRIMARY KEY, is_canceled INTEGER DEFAULT 0',
            'online_store_account_links' => 'id INTEGER PRIMARY KEY, user_id INTEGER, customer_id INTEGER UNIQUE, seller_id INTEGER UNIQUE, role TEXT, account_source TEXT, status TEXT, linked_by INTEGER, verified_by INTEGER, verified_at TEXT, created_at TEXT, updated_at TEXT, UNIQUE(user_id, role)',
            'online_store_audit_events' => 'id INTEGER PRIMARY KEY, actor_user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, before_values TEXT, after_values TEXT, request_id TEXT, ip_address TEXT, occurred_at TEXT, created_at TEXT, updated_at TEXT',
        ] as $table => $columns) {
            $db->exec("CREATE TABLE {$table} ({$columns})");
        }
    }
}
