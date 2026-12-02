<?php

namespace Tests\Support;

use PDO;

/** Existing support schema subset for synthetic, anchored RAM connections. */
final class Phase8SupportSchema
{
    public static function create(PDO $db): void
    {
        foreach ($db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
            if ($database['file'] !== '') {
                throw new \LogicException('Support contracts require RAM only.');
            }
        }
        $db->exec("CREATE TABLE support_conversations(id INTEGER PRIMARY KEY, source TEXT DEFAULT 'employee', employee_id INTEGER, created_by_user_id INTEGER,
            requester_user_id INTEGER, assigned_to_user_id INTEGER, employee_suggestion_id INTEGER, context_type TEXT DEFAULT 'general', online_store_listing_id INTEGER,
            context_snapshot TEXT, subject TEXT, status TEXT DEFAULT 'open', priority TEXT DEFAULT 'normal', last_message TEXT, last_message_at TEXT,
            employee_unread_count INTEGER DEFAULT 0, requester_unread_count INTEGER DEFAULT 0, support_unread_count INTEGER DEFAULT 0,
            first_support_response_at TEXT, last_requester_message_at TEXT, last_support_message_at TEXT, closed_by_user_id INTEGER, closed_at TEXT,
            created_at TEXT, updated_at TEXT, deleted_at TEXT)");
        $db->exec('CREATE TABLE support_message_reactions(id INTEGER PRIMARY KEY, support_message_id INTEGER, user_id INTEGER, employee_detail_id INTEGER, reaction TEXT, created_at TEXT, updated_at TEXT, UNIQUE(support_message_id,user_id))');
        $db->exec("CREATE TABLE support_messages(id INTEGER PRIMARY KEY, support_conversation_id INTEGER, client_message_id TEXT,
            sender_user_id INTEGER, sender_employee_id INTEGER, sender_type TEXT DEFAULT 'employee', message_type TEXT DEFAULT 'text', body TEXT, read_at TEXT,
            created_at TEXT, updated_at TEXT, UNIQUE(support_conversation_id,client_message_id))");
    }
}
