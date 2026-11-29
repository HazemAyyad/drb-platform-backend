<?php

namespace Tests\Support;

use LogicException;
use PDO;

/** Schema metadata only; no imported SQL, row data, or persistent database. */
final class EmployeeWorkspaceSchema
{
    public static function create(PDO $memory): void
    {
        if ($memory->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new LogicException('SQLite RAM fixture required.');
        }
        foreach ($memory->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
            if ($database['file'] !== '') {
                throw new LogicException('Employee fixtures forbid database files.');
            }
        }
        $reference = json_decode(file_get_contents(base_path('architecture/reference/production-schema-20261118.json')), true, 32, JSON_THROW_ON_ERROR);
        foreach ($reference['tables'] as $table => $columns) {
            $existing = $memory->query('PRAGMA table_info("'.$table.'")')->fetchAll(PDO::FETCH_ASSOC);
            $have = array_column($existing, 'name');
            $definitions = [];
            foreach ($columns as $column => $metadata) {
                $type = preg_match('/int/i', $metadata['type']) ? 'INTEGER'
                    : (preg_match('/decimal|float|double/i', $metadata['type']) ? 'REAL' : 'TEXT');
                $definition = '"'.$column.'" '.$type;
                if ($existing === [] && $column === 'id') {
                    $definition .= ' PRIMARY KEY';
                }
                $definitions[] = $definition;
                if ($existing !== [] && ! in_array($column, $have, true)) {
                    $memory->exec('ALTER TABLE "'.$table.'" ADD COLUMN '.$definition);
                }
            }
            if ($existing === []) {
                $memory->exec('CREATE TABLE "'.$table.'" ('.implode(',', $definitions).')');
            }
        }
        foreach (['employee_tasks', 'employee_task_templates', 'employee_task_occurrences'] as $table) {
            $memory->exec('ALTER TABLE "'.$table.'" ADD COLUMN is_paused INTEGER DEFAULT 0');
        }
        $memory->exec('CREATE TABLE IF NOT EXISTS _retail_platform_identity (store_uuid TEXT, resource_uuid TEXT)');
    }
}
