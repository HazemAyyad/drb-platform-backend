<?php

namespace App\Tenancy\Operations;

final class BackupCipher
{
    private const MAGIC = "RTPB1\0";

    private const CHUNK = 1024 * 1024;

    public function key(): string
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new OperationFailed('sodium_extension_required');
        }
        $key = base64_decode((string) config('tenant_operations.backup_key'), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new OperationFailed('independent_backup_key_required');
        }

        return $key;
    }

    public function encrypt(string $source, string $target): void
    {
        $input = fopen($source, 'rb');
        if (! $input) {
            throw new OperationFailed('backup_stream_unavailable');
        }
        try {
            $this->encryptStream($target, function (callable $write) use ($input): void {
                while (! feof($input)) {
                    $data = fread($input, self::CHUNK);
                    if ($data === false) {
                        throw new OperationFailed('backup_read_failed');
                    }
                    $write($data);
                }
            });
        } finally {
            fclose($input);
        }
    }

    /** Write the existing RTPB1 format without a plaintext archive on disk. */
    public function encryptStream(string $target, callable $producer): array
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key());
        $output = fopen($target, 'xb');
        if (! $output) {
            throw new OperationFailed('backup_stream_unavailable');
        }
        $digest = hash_init('sha256');
        $bytes = 0;
        $completed = false;
        try {
            chmod($target, 0600);
            $this->write($output, self::MAGIC.$header);
            $producer(function (string $data) use (&$state, $output, $digest, &$bytes): int {
                $length = strlen($data);
                $bytes += $length;
                if ($bytes > config('tenant_operations.max_archive_bytes')) {
                    throw new OperationFailed('backup_size_limit');
                }
                hash_update($digest, $data);
                for ($offset = 0; $offset < $length; $offset += self::CHUNK) {
                    $encrypted = sodium_crypto_secretstream_xchacha20poly1305_push($state, substr($data, $offset, self::CHUNK));
                    $this->write($output, pack('N', strlen($encrypted)).$encrypted);
                }

                return $length;
            });
            $final = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->write($output, pack('N', strlen($final)).$final);
            if (! fflush($output)) {
                throw new OperationFailed('backup_write_failed');
            }
            $completed = true;

            return ['archive_sha256' => hash_final($digest), 'archive_bytes' => $bytes];
        } finally {
            fclose($output);
            if (! $completed) {
                unlink($target);
            }
        }
    }

    public function decrypt(string $source, string $target): void
    {
        $key = $this->key();
        $input = fopen($source, 'rb');
        $output = fopen($target, 'xb');
        if (! $input || ! $output) {
            throw new OperationFailed('backup_stream_unavailable');
        }
        try {
            if (fread($input, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new OperationFailed('invalid_backup_format');
            }
            $header = fread($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            $total = 0;
            $final = false;
            while (! feof($input)) {
                $length = fread($input, 4);
                if (strlen($length) !== 4) {
                    throw new OperationFailed('truncated_backup');
                }
                $size = unpack('Nsize', $length)['size'];
                if ($size < 17 || $size > self::CHUNK + 17) {
                    throw new OperationFailed('invalid_backup_chunk');
                }
                $data = '';
                while (strlen($data) < $size && ! feof($input)) {
                    $data .= fread($input, $size - strlen($data));
                }
                $decrypted = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $data);
                if ($decrypted === false) {
                    throw new OperationFailed('backup_authentication_failed');
                }
                [$plain, $tag] = $decrypted;
                $total += strlen($plain);
                if ($total > config('tenant_operations.max_archive_bytes')) {
                    throw new OperationFailed('backup_size_limit');
                }
                $this->write($output, $plain);
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    $final = true;
                    if (fread($input, 1) !== '') {
                        throw new OperationFailed('backup_trailing_data');
                    }
                    break;
                }
            }
            if (! $final) {
                throw new OperationFailed('backup_final_tag_missing');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    private function write($output, string $data): void
    {
        if (fwrite($output, $data) !== strlen($data)) {
            throw new OperationFailed('backup_write_failed');
        }
    }
}
