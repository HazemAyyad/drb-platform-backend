<?php

declare(strict_types=1);
use App\Tenancy\Operations\BackupCipher;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

/** File-only quarantine verification. Never boot Laravel or execute SQL. */
function obAssert(bool $condition, string $code): void
{
    if (! $condition) {
        throw new RuntimeException($code);
    }
}

function obVerify(array $input): array
{
    $root = 'F:/retail-platform-build-cache/tenant-backups';
    $artifact = $input['artifact'] ?? '';
    $workspace = $input['workspace'] ?? '';
    obAssert(is_string($artifact) && dirname($artifact) === $root && is_file($artifact) && ! is_link($artifact), 'offsite_artifact_required');
    obAssert(is_string($workspace) && dirname($workspace) === $root
        && preg_match('/^\.verify-[a-f0-9]{32}$/D', basename($workspace)) === 1
        && is_dir($workspace) && ! is_link($workspace) && scandir($workspace) === ['.', '..'], 'empty_private_verification_workspace_required');
    foreach ([$root, $workspace] as $path) {
        obAssert(str_replace('\\', '/', (string) realpath($path)) === $path, 'offsite_path_scope');
    }
    obAssert(is_int($input['artifact_bytes'] ?? null) && $input['artifact_bytes'] > 0
        && $input['artifact_bytes'] <= 10 * 1024 ** 3 && filesize($artifact) === $input['artifact_bytes']
        && is_string($input['artifact_sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $input['artifact_sha256']) === 1
        && hash_file('sha256', $artifact) === $input['artifact_sha256'], 'offsite_ciphertext_changed');
    $key = base64_decode($input['key'] ?? '', true);
    obAssert(is_string($key) && strlen($key) === 32
        && hash('sha256', $key) === ($input['key_sha256'] ?? ''), 'protected_backup_key_required');
    $container = new Container;
    Container::setInstance($container);
    $container->instance('config', new Repository(['tenant_operations' => [
        'backup_key' => $input['key'], 'max_archive_bytes' => 10 * 1024 ** 3,
    ]]));
    $plain = $workspace.'/snapshot.zip';
    $zip = new ZipArchive;
    $opened = false;
    try {
        (new BackupCipher)->decrypt($artifact, $plain);
        if (isset($input['archive_sha256'])) {
            obAssert(is_int($input['archive_bytes'] ?? null) && filesize($plain) === $input['archive_bytes']
                && is_string($input['archive_sha256']) && hash_file('sha256', $plain) === $input['archive_sha256'], 'offsite_plaintext_archive_changed');
        }
        obAssert($zip->open($plain) === true, 'offsite_zip_invalid');
        $opened = true;
        $manifest = json_decode($zip->getFromName('manifest.json', 4 * 1024 * 1024) ?: '', true, 64, JSON_THROW_ON_ERROR);
        obAssert(($manifest['format'] ?? null) === 1
            && ($manifest['store_id'] ?? '') === '11111111-1111-4111-8111-111111111111'
            && ($manifest['purpose'] ?? '') === 'unbound_employee_migration_rehearsal'
            && is_array($manifest['table_counts'] ?? null) && is_array($manifest['files'] ?? null)
            && count($manifest['files']) <= 100000 && is_int($manifest['database_bytes'] ?? null), 'offsite_manifest_scope');
        $entries = ['database.sql' => ['bytes' => $manifest['database_bytes'], 'sha256' => $manifest['database_sha256'] ?? null]];
        foreach ($manifest['files'] as $name => $metadata) {
            obAssert(is_string($name) && str_starts_with($name, 'employee-media/')
                && ! str_contains($name, '\\') && ! str_contains($name, ':') && ! str_contains($name, "\0")
                && ! array_intersect(explode('/', $name), ['', '.', '..']), 'offsite_entry_scope');
            $entries['files/'.$name] = $metadata;
        }
        obAssert($zip->numFiles === count($entries) + 1, 'offsite_entry_set_changed');
        $seen = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            obAssert(is_string($name) && ! isset($seen[$name]) && ($name === 'manifest.json' || isset($entries[$name])), 'offsite_entry_set_changed');
            $seen[$name] = true;
        }
        $total = 0;
        foreach ($entries as $name => $metadata) {
            obAssert(is_array($metadata) && is_int($metadata['bytes'] ?? null) && $metadata['bytes'] >= 0
                && is_string($metadata['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $metadata['sha256']) === 1, 'offsite_entry_metadata_invalid');
            $total += $metadata['bytes'];
            obAssert($total <= 10 * 1024 ** 3, 'offsite_size_limit');
            $stat = $zip->statName($name);
            obAssert($stat !== false && $stat['size'] === $metadata['bytes'], 'offsite_entry_size_changed');
            $stream = $zip->getStream($name);
            obAssert(is_resource($stream), 'offsite_entry_unavailable');
            $digest = hash_init('sha256');
            $bytes = 0;
            try {
                while (! feof($stream)) {
                    $data = fread($stream, 1024 * 1024);
                    obAssert($data !== false, 'offsite_entry_read_failed');
                    $bytes += strlen($data);
                    obAssert($bytes <= $metadata['bytes'], 'offsite_entry_size_changed');
                    hash_update($digest, $data);
                }
            } finally {
                fclose($stream);
            }
            obAssert($bytes === $metadata['bytes'] && hash_final($digest) === $metadata['sha256'], 'offsite_entry_checksum_changed');
        }

        return ['artifact_sha256' => $input['artifact_sha256'], 'artifact_bytes' => $input['artifact_bytes'],
            'archive_authenticated' => true, 'all_entry_hashes_verified' => true,
            'file_count' => count($manifest['files']), 'table_count' => count($manifest['table_counts']),
            'restore_executed' => false, 'database_connection_opened' => false];
    } finally {
        if ($opened) {
            $zip->close();
        }
        if (is_file($plain) && ! is_link($plain)) {
            unlink($plain);
        }
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    try {
        echo json_encode(obVerify(json_decode(stream_get_contents(STDIN), true, 64, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $error) {
        // Never echo exception text or arguments from a secret-bearing process.
        fwrite(STDERR, "offsite_backup_verification_failed\n");
        exit(1);
    }
}
