<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\Store;
use App\Tenancy\Operations\BackupCipher;
use App\Tenancy\Operations\MysqlSnapshot;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\TenantFiles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/** The original hourly database-only backup, encrypted and isolated per store. */
final class ScheduledDatabaseBackup
{
    public function create(Store $store, string $runId): void
    {
        $files = app(TenantFiles::class);
        $root = $files->root('backup_root');
        $directory = $files->within($root, 'scheduled-databases/'.$store->id);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new OperationFailed('scheduled_backup_directory_unavailable');
        }
        $target = $files->within($directory, $runId.'.sql.gz.rtpb');
        $workspace = $files->workspace();
        try {
            $sql = app(MysqlSnapshot::class)->export($store->connection_config, $workspace);
            $archive = $workspace.'/database.sql.gz.rtpb';
            $input = fopen($sql, 'rb');
            if (! $input) throw new OperationFailed('scheduled_backup_read_failed');
            try {
                $stream = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
                if ($stream === false) throw new OperationFailed('scheduled_backup_compression_failed');
                app(BackupCipher::class)->encryptStream($archive, function (callable $write) use ($input, $stream) {
                    while (! feof($input)) {
                        $data = fread($input, 1024 * 1024);
                        if ($data === false) throw new OperationFailed('scheduled_backup_read_failed');
                        $compressed = deflate_add($stream, $data, ZLIB_NO_FLUSH);
                        if ($compressed === false) throw new OperationFailed('scheduled_backup_compression_failed');
                        $write($compressed);
                    }
                    $final = deflate_add($stream, '', ZLIB_FINISH);
                    if ($final === false) throw new OperationFailed('scheduled_backup_compression_failed');
                    $write($final);
                });
            } finally {
                fclose($input);
            }
            if (is_file($target) || ! rename($archive, $target)) {
                throw new OperationFailed('scheduled_backup_publish_failed');
            }
            Log::info('platform.scheduled_database_backup', ['store_id' => $store->id, 'run_id' => $runId,
                'bytes' => filesize($target), 'sha256' => hash_file('sha256', $target)]);
            $this->prune($directory, $target);
        } finally {
            $files->cleanup($workspace);
        }
    }

    private function prune(string $directory, string $current): void
    {
        $cutoff = CarbonImmutable::now()->subDays(max(1, (int) config('database_backup.keep_days', 4)))->timestamp;
        foreach (new \DirectoryIterator($directory) as $file) {
            if (! $file->isFile() || $file->isLink() || $file->getPathname() === $current
                || ! preg_match('/^[a-f0-9-]{36}\.sql\.gz\.rtpb$/D', $file->getFilename()) || $file->getMTime() >= $cutoff) continue;
            if (! unlink($file->getPathname())) throw new OperationFailed('scheduled_backup_retention_failed');
        }
    }
}
