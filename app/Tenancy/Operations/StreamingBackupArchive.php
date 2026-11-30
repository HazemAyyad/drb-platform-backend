<?php

namespace App\Tenancy\Operations;

use GuzzleHttp\Psr7\FnStream;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/** Standard ZIP64 inside RTPB1; only the encrypted archive occupies disk. */
final class StreamingBackupArchive
{
    public function create(string $target, array $manifest, string $sql, callable $resolveFile): array
    {
        return app(BackupCipher::class)->encryptStream($target, function (callable $write) use ($manifest, $sql, $resolveFile): void {
            $stream = new FnStream([
                'write' => $write,
                'isReadable' => static fn () => false,
                'isWritable' => static fn () => true,
                'isSeekable' => static fn () => false,
                'close' => static fn () => null,
                'getSize' => static fn () => null,
            ]);
            $zip = new ZipStream(outputStream: $stream, sendHttpHeaders: false);
            $zip->addFile('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
            $this->addVerifiedFile($zip, 'database.sql', $sql,
                ['bytes' => $manifest['database_bytes'], 'sha256' => $manifest['database_sha256']], CompressionMethod::DEFLATE);
            foreach ($manifest['files'] as $name => $metadata) {
                $this->addVerifiedFile($zip, 'files/'.$name, $resolveFile($name), $metadata, CompressionMethod::STORE);
            }
            $zip->finish();
        });
    }

    private function addVerifiedFile(ZipStream $zip, string $name, string $path, array $metadata, CompressionMethod $compression): void
    {
        if (! is_file($path) || is_link($path) || filesize($path) !== $metadata['bytes']) {
            throw new OperationFailed('snapshot_changed_or_too_large');
        }
        $input = fopen($path, 'rb');
        if (! $input) {
            throw new OperationFailed('backup_stream_unavailable');
        }
        $digest = hash_init('sha256');
        $bytes = 0;
        $stream = new FnStream([
            'read' => static function (int $length) use ($input, $digest, &$bytes, $metadata): string {
                $data = fread($input, $length);
                if ($data === false) {
                    throw new OperationFailed('backup_read_failed');
                }
                $bytes += strlen($data);
                if ($bytes > $metadata['bytes']) {
                    throw new OperationFailed('snapshot_changed_or_too_large');
                }
                hash_update($digest, $data);

                return $data;
            },
            'eof' => static fn () => feof($input),
            'isReadable' => static fn () => true,
            'isWritable' => static fn () => false,
            'isSeekable' => static fn () => false,
            'getSize' => static fn () => $metadata['bytes'],
            'close' => static fn () => null,
        ]);
        try {
            $zip->addFileFromPsr7Stream($name, $stream, compressionMethod: $compression, enableZeroHeader: true);
            if ($bytes !== $metadata['bytes'] || ! hash_equals($metadata['sha256'], hash_final($digest))) {
                throw new OperationFailed('snapshot_changed_or_too_large');
            }
        } finally {
            fclose($input);
        }
    }
}
