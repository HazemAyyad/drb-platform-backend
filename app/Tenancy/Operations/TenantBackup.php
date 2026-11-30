<?php

namespace App\Tenancy\Operations;

use App\Models\Platform\Store;
use App\Models\Platform\TenantDatabaseResource;
use App\Models\Platform\TenantOperationRun;
use App\Services\Platform\PlatformAudit;
use Illuminate\Support\Facades\DB;
use ZipArchive;

class TenantBackup
{
    public function artifact(TenantOperationRun $run): string
    {
        return app(TenantFiles::class)->within(app(TenantFiles::class)->root('backup_root'), $run->store_id.'/'.$run->id.'.rtb');
    }

    public function create(TenantOperationRun $run, Store $store): array
    {
        app(BackupCipher::class)->key();
        $files = app(TenantFiles::class);
        $workspace = $files->workspace();
        try {
            $manifest = app(TenantExecution::class)->run($store, function ($connection) use ($run, $store, $workspace, $files) {
                $this->assertSupportedSchema($store, $connection);
                $sql = app(MysqlSnapshot::class)->export($store->connection_config, $workspace);

                return ['format' => 1, 'store_id' => $store->id, 'backup_id' => $run->id,
                    'database_sha256' => hash_file('sha256', $sql), 'database_bytes' => filesize($sql),
                    'table_counts' => $this->tableCounts($connection),
                    'table_checksums' => $this->tableChecksums($connection),
                    'migrations' => $connection->table('migrations')->orderBy('migration')->pluck('migration')->all(),
                    'files' => $files->manifest($files->namespace($store->id))];
            });
            $archive = app(StreamingBackupArchive::class)->create($workspace.'/snapshot.rtb', $manifest,
                $workspace.'/database.sql', fn (string $name) => $files->within($files->namespace($store->id), $name));
            if ($files->manifest($files->namespace($store->id)) !== $manifest['files']) {
                throw new OperationFailed('snapshot_changed_or_too_large');
            }
            $target = $this->artifact($run);
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0700, true);
            }
            // An interrupted attempt may leave only this run's unregistered file.
            if (is_file($target) && ! unlink($target)) {
                throw new OperationFailed('backup_retry_artifact_unavailable');
            }
            if (! rename($workspace.'/snapshot.rtb', $target)) {
                throw new OperationFailed('backup_publish_failed');
            }

            return ['artifact_sha256' => hash_file('sha256', $target), 'artifact_bytes' => filesize($target),
                'expires_at' => now()->addDays(max(1, (int) config('tenant_operations.retention_days'))),
                'details' => ['file_count' => count($manifest['files']), 'table_count' => count($manifest['table_counts'])] + $archive];
        } finally {
            $files->cleanup($workspace);
        }
    }

    public function restore(TenantOperationRun $run, TenantOperationRun $backup, Store $store, TenantDatabaseResource $resource): array
    {
        $artifact = $this->artifact($backup);
        if ($backup->kind !== 'backup' || $backup->status !== 'succeeded' || $backup->store_id !== $store->id
            || $backup->pruned_at || ! is_file($artifact)
            || ! hash_equals((string) $backup->artifact_sha256, hash_file('sha256', $artifact))) {
            throw new OperationFailed('backup_unavailable_or_checksum_mismatch');
        }
        $files = app(TenantFiles::class);
        $workspace = $files->workspace();
        try {
            app(BackupCipher::class)->decrypt($artifact, $workspace.'/snapshot.zip');
            $zip = new ZipArchive;
            if ($zip->open($workspace.'/snapshot.zip') !== true) {
                throw new OperationFailed('invalid_backup_archive');
            }
            try {
                $raw = $zip->getFromName('manifest.json', 4 * 1024 * 1024);
                $manifest = json_decode($raw ?: '', true, flags: JSON_THROW_ON_ERROR);
                if (($manifest['store_id'] ?? null) !== $store->id || ($manifest['backup_id'] ?? null) !== $backup->id
                    || ($manifest['format'] ?? null) !== 1 || ! is_array($manifest['files'] ?? null)
                    || $zip->numFiles !== count($manifest['files']) + 2) {
                    throw new OperationFailed('backup_manifest_mismatch');
                }
                $expandedBytes = $manifest['database_bytes'] + array_sum(array_column($manifest['files'], 'bytes'));
                if (count($manifest['files']) > 100000 || $expandedBytes > config('tenant_operations.max_archive_bytes')) {
                    throw new OperationFailed('backup_size_limit');
                }
                $this->extract($zip, 'database.sql', $workspace.'/database.sql',
                    $manifest['database_sha256'], $manifest['database_bytes']);
                $sandbox = $files->within($files->root('backup_root'), 'restore-sandboxes/'.$run->id.'/files');
                if (! is_dir($sandbox)) {
                    mkdir($sandbox, 0700, true);
                }
                foreach ($manifest['files'] as $name => $metadata) {
                    $target = $files->within($sandbox, $name);
                    if (! is_dir(dirname($target))) {
                        mkdir(dirname($target), 0700, true);
                    }
                    $this->extract($zip, 'files/'.$name, $target, $metadata['sha256'], $metadata['bytes']);
                }
                if ($files->manifest($sandbox) !== $manifest['files']) {
                    throw new OperationFailed('restored_file_manifest_mismatch');
                }
            } finally {
                $zip->close();
            }
            $targetStore = clone $store;
            $targetStore->forceFill(['database_name' => $resource->database_name, 'connection_config' => $resource->connection_config]);
            app(TenantExecution::class)->run($targetStore, function ($connection) use ($resource, $manifest, $workspace) {
                app(TenantDatabaseAllocator::class)->assertIdentity($resource, $connection);
                // Dedicated target account has privileges ONLY on this new DB.
                app(MysqlSnapshot::class)->restore($resource->connection_config, $workspace);
                app(TenantDatabaseAllocator::class)->assertIdentity($resource, $connection);
                if ($this->tableCounts($connection) !== $manifest['table_counts']
                    || $this->tableChecksums($connection) !== $manifest['table_checksums']
                    || $connection->table('migrations')->orderBy('migration')->pluck('migration')->all() !== $manifest['migrations']) {
                    throw new OperationFailed('restored_database_verification_failed');
                }
            });
            $backup->update(['restored_at' => now()]);

            return ['details' => ['verified' => true, 'file_count' => count($manifest['files']),
                'table_count' => count($manifest['table_counts']), 'resource_id' => $resource->id,
                'live_connection_unchanged' => true]];
        } finally {
            $files->cleanup($workspace);
        }
    }

    /** Authenticate and hash archive entries without extracting a second set of files. */
    public function verify(TenantOperationRun $backup, Store $store): array
    {
        $artifact = $this->artifact($backup);
        if ($backup->kind !== 'backup' || $backup->status !== 'succeeded' || $backup->store_id !== $store->id
            || $backup->pruned_at || ! is_file($artifact) || (int) $backup->artifact_bytes !== filesize($artifact)
            || ! hash_equals((string) $backup->artifact_sha256, hash_file('sha256', $artifact))) {
            throw new OperationFailed('backup_unavailable_or_checksum_mismatch');
        }
        $files = app(TenantFiles::class);
        $workspace = $files->workspace();
        try {
            app(BackupCipher::class)->decrypt($artifact, $workspace.'/snapshot.zip');
            $zip = new ZipArchive;
            if ($zip->open($workspace.'/snapshot.zip') !== true) {
                throw new OperationFailed('invalid_backup_archive');
            }
            try {
                $raw = $zip->getFromName('manifest.json', 4 * 1024 * 1024);
                $manifest = json_decode($raw ?: '', true, flags: JSON_THROW_ON_ERROR);
                if (($manifest['format'] ?? null) !== 1 || ($manifest['store_id'] ?? null) !== $store->id
                    || ($manifest['backup_id'] ?? null) !== $backup->id || ! is_array($manifest['files'] ?? null)
                    || ! is_array($manifest['table_counts'] ?? null) || ! is_int($manifest['database_bytes'] ?? null)
                    || ! is_string($manifest['database_sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $manifest['database_sha256'])
                    || $manifest['database_bytes'] < 1 || count($manifest['files']) > 100000
                    || $zip->numFiles !== count($manifest['files']) + 2) {
                    throw new OperationFailed('backup_manifest_mismatch');
                }
                $expandedBytes = $manifest['database_bytes'];
                foreach ($manifest['files'] as $name => $metadata) {
                    if (! is_string($name) || ! is_array($metadata) || ! is_int($metadata['bytes'] ?? null)
                        || $metadata['bytes'] < 0 || ! is_string($metadata['sha256'] ?? null)
                        || ! preg_match('/^[a-f0-9]{64}$/D', $metadata['sha256'])) {
                        throw new OperationFailed('backup_manifest_mismatch');
                    }
                    $files->within($workspace.'/files', $name);
                    $expandedBytes += $metadata['bytes'];
                }
                if ($expandedBytes > config('tenant_operations.max_archive_bytes')) {
                    throw new OperationFailed('backup_size_limit');
                }
                $this->readEntry($zip, 'database.sql', null, $manifest['database_sha256'], $manifest['database_bytes']);
                foreach ($manifest['files'] as $name => $metadata) {
                    $this->readEntry($zip, 'files/'.$name, null, $metadata['sha256'], $metadata['bytes']);
                }

                return ['archive_verified' => true, 'database_checksum_verified' => true,
                    'file_count' => count($manifest['files']), 'table_count' => count($manifest['table_counts']), 'restore_executed' => false];
            } finally {
                $zip->close();
            }
        } finally {
            $files->cleanup($workspace);
        }
    }

    public function prune(string $storeId): int
    {
        $latest = TenantOperationRun::where('store_id', $storeId)->where('kind', 'backup')
            ->where('status', 'succeeded')->whereNull('pruned_at')->latest('created_at')->first();
        $count = 0;
        foreach (TenantOperationRun::where('store_id', $storeId)->where('kind', 'backup')->where('status', 'succeeded')
            ->whereNull('pruned_at')->where('expires_at', '<', now())->where('id', '!=', $latest?->id)->get() as $backup) {
            $path = $this->artifact($backup);
            if (is_file($path) && ! hash_equals((string) $backup->artifact_sha256, hash_file('sha256', $path))) {
                throw new OperationFailed('backup_retention_checksum_mismatch');
            }
            if (is_file($path) && ! unlink($path)) {
                throw new OperationFailed('backup_retention_delete_failed');
            }
            $backup->update(['pruned_at' => now()]);
            app(PlatformAudit::class)->record('tenant.backup_pruned', $backup);
            $count++;
        }

        return $count;
    }

    private function extract(ZipArchive $zip, string $name, string $target, string $hash, int $bytes): void
    {
        $this->readEntry($zip, $name, $target, $hash, $bytes);
    }

    private function readEntry(ZipArchive $zip, string $name, ?string $target, string $hash, int $bytes): void
    {
        $stat = $zip->statName($name);
        if (! $stat || $stat['size'] !== $bytes || $bytes < 0 || $bytes > config('tenant_operations.max_archive_bytes')) {
            throw new OperationFailed('archive_entry_size_mismatch');
        }
        $input = $zip->getStream($name);
        $output = $target === null ? null : fopen($target, 'wb');
        if (! $input || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new OperationFailed('archive_entry_unavailable');
        }
        $digest = hash_init('sha256');
        $size = 0;
        try {
            while (! feof($input)) {
                $data = fread($input, 1024 * 1024);
                if ($data === false) {
                    throw new OperationFailed('archive_entry_unavailable');
                }
                $size += strlen($data);
                if ($size > $bytes) {
                    throw new OperationFailed('archive_entry_size_mismatch');
                }
                hash_update($digest, $data);
                if ($output !== null && fwrite($output, $data) !== strlen($data)) {
                    throw new OperationFailed('archive_entry_unavailable');
                }
            }
        } finally {
            fclose($input);
            if ($output !== null) {
                fclose($output);
            }
        }
        if ($size !== $bytes || ! hash_equals($hash, hash_final($digest))) {
            throw new OperationFailed('archive_entry_checksum_mismatch');
        }
    }

    private function tableCounts($connection): array
    {
        $counts = [];
        foreach ($connection->getSchemaBuilder()->getTableListing(null, false) as $table) {
            if ($table !== '_retail_platform_identity') {
                $counts[$table] = $connection->table($table)->count();
            }
        }
        ksort($counts);

        return $counts;
    }

    private function assertSupportedSchema(Store $store, $connection): void
    {
        $tables = $connection->select('SELECT TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$store->database_name]);
        foreach ($tables as $table) {
            if ($table->TABLE_TYPE !== 'BASE TABLE' || $table->ENGINE !== 'InnoDB') {
                throw new OperationFailed('backup_requires_innodb_tables_only');
            }
        }
        foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA'] as $table => $column) {
            $row = $connection->selectOne('SELECT COUNT(*) AS total FROM information_schema.'.$table.' WHERE '.$column.' = ?', [$store->database_name]);
            if ((int) $row->total !== 0) {
                throw new OperationFailed('backup_programmable_objects_not_supported');
            }
        }
    }

    private function tableChecksums($connection): array
    {
        $checksums = [];
        foreach (array_keys($this->tableCounts($connection)) as $table) {
            $wrapped = $connection->getQueryGrammar()->wrapTable($table);
            $row = $connection->selectOne('CHECKSUM TABLE '.$wrapped.' EXTENDED');
            if ($row->Checksum === null) {
                throw new OperationFailed('table_checksum_unavailable');
            }
            $checksums[$table] = (string) $row->Checksum;
        }

        return $checksums;
    }
}
