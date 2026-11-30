<?php

namespace Tests\Feature\Phase9;

use App\Models\Platform\TenantOperationRun;
use App\Tenancy\Operations\BackupCipher;
use App\Tenancy\Operations\MysqlSnapshot;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\StreamingBackupArchive;
use App\Tenancy\Operations\TenantBackup;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\Phase8MemoryTestCase;
use ZipArchive;

class TenantBackupArtifactTest extends Phase8MemoryTestCase
{
    private string $artifactRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artifactRoot = 'F:/retail-platform-build-cache/backup-artifact-tests/'.Str::uuid();
        config()->set('tenant_operations.backup_root', $this->artifactRoot.'/backups');
        config()->set('tenant_operations.files_root', $this->artifactRoot.'/files');
        config()->set('tenant_operations.backup_key', base64_encode(str_repeat('b', 32)));
        $snapshot = \Mockery::mock(MysqlSnapshot::class);
        $snapshot->shouldNotReceive('export');
        $snapshot->shouldNotReceive('restore');
        $this->app->instance(MysqlSnapshot::class, $snapshot);
    }

    private function archive(?callable $change = null): TenantOperationRun
    {
        File::ensureDirectoryExists($this->artifactRoot);
        $run = TenantOperationRun::create(['store_id' => $this->stores['a']->id, 'kind' => 'backup',
            'idempotency_key' => (string) Str::uuid(), 'status' => 'succeeded']);
        // Deliberately never executed: verification authenticates bytes only.
        $sql = 'CREATE TABLE synthetic_marker (id INTEGER);';
        $content = 'Synthetic private attachment';
        $name = 'SupportAttachments/proof.txt';
        $manifest = ['format' => 1, 'store_id' => $run->store_id, 'backup_id' => $run->id,
            'database_bytes' => strlen($sql), 'database_sha256' => hash('sha256', $sql),
            'table_counts' => ['synthetic_marker' => 0], 'table_checksums' => ['synthetic_marker' => null], 'migrations' => [],
            'files' => [$name => ['bytes' => strlen($content), 'sha256' => hash('sha256', $content)]]];
        if ($change) {
            $change($manifest);
        }
        $zipPath = $this->artifactRoot.'/'.Str::uuid().'.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL));
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->addFromString('database.sql', $sql);
        $zip->addFromString('files/'.$name, $content);
        $this->assertTrue($zip->close());
        $artifact = app(TenantBackup::class)->artifact($run);
        File::ensureDirectoryExists(dirname($artifact));
        app(BackupCipher::class)->encrypt($zipPath, $artifact);
        $run->update(['artifact_sha256' => hash_file('sha256', $artifact), 'artifact_bytes' => filesize($artifact)]);

        return $run->fresh();
    }

    public function test_authenticated_archive_verifies_dump_and_files_without_import_or_restore_markers(): void
    {
        $run = $this->archive();
        $verified = app(TenantBackup::class)->verify($run, $this->stores['a']);
        $this->assertSame(['archive_verified' => true, 'database_checksum_verified' => true,
            'file_count' => 1, 'table_count' => 1, 'restore_executed' => false], $verified);
        $this->assertNull($run->fresh()->restored_at);
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame([], File::directories($this->artifactRoot.'/backups/.work'));
    }

    public function test_other_store_cannot_verify_an_archive_and_modified_ciphertext_is_rejected(): void
    {
        $run = $this->archive();
        try {
            app(TenantBackup::class)->verify($run, $this->stores['b']);
            $this->fail();
        } catch (OperationFailed $error) {
            $this->assertSame('backup_unavailable_or_checksum_mismatch', $error->getMessage());
        }
        file_put_contents(app(TenantBackup::class)->artifact($run), 'tampered', FILE_APPEND);
        $this->expectException(OperationFailed::class);
        $this->expectExceptionMessage('backup_unavailable_or_checksum_mismatch');
        app(TenantBackup::class)->verify($run, $this->stores['a']);
    }

    public function test_changed_dump_bytes_fail_even_when_the_encrypted_archive_hash_matches(): void
    {
        $run = $this->archive(function (&$manifest) {
            $manifest['database_sha256'] = str_repeat('0', 64);
        });
        $this->expectException(OperationFailed::class);
        app(TenantBackup::class)->verify($run, $this->stores['a']);
    }

    public function test_traversal_manifest_is_rejected_before_extraction_outside_the_private_workspace(): void
    {
        $run = $this->archive(function (&$manifest) {
            $manifest['files']['../../escape.txt'] = array_values($manifest['files'])[0];
            unset($manifest['files']['SupportAttachments/proof.txt']);
        });
        $this->expectException(OperationFailed::class);
        $this->expectExceptionMessage('invalid_relative_path');
        app(TenantBackup::class)->verify($run, $this->stores['a']);
    }

    public function test_streamed_zip_uses_existing_cipher_and_verifier_without_a_plaintext_creation_archive(): void
    {
        File::ensureDirectoryExists($this->artifactRoot);
        $run = TenantOperationRun::create(['store_id' => $this->stores['a']->id, 'kind' => 'backup',
            'idempotency_key' => (string) Str::uuid(), 'status' => 'succeeded']);
        $sql = $this->artifactRoot.'/synthetic.sql';
        file_put_contents($sql, 'Synthetic SQL bytes, never executed.');
        $attachment = $this->artifactRoot.'/source.bin';
        file_put_contents($attachment, random_bytes(2 * 1024 * 1024 + 137));
        $manifest = ['format' => 1, 'store_id' => $run->store_id, 'backup_id' => $run->id,
            'database_bytes' => filesize($sql), 'database_sha256' => hash_file('sha256', $sql),
            'table_counts' => ['synthetic' => 0], 'files' => [
                'SupportAttachments/صورة ١.bin' => ['bytes' => filesize($attachment), 'sha256' => hash_file('sha256', $attachment)],
            ]];
        $target = app(TenantBackup::class)->artifact($run);
        File::ensureDirectoryExists(dirname($target));
        $result = app(StreamingBackupArchive::class)->create($target, $manifest, $sql, fn () => $attachment);
        $this->assertSame([], File::glob($this->artifactRoot.'/*.zip'));
        $run->update(['artifact_sha256' => hash_file('sha256', $target), 'artifact_bytes' => filesize($target)]);
        $verified = app(TenantBackup::class)->verify($run->fresh(), $this->stores['a']);
        $this->assertTrue($verified['archive_verified']);
        $this->assertSame(1, $verified['file_count']);
        $plain = $this->artifactRoot.'/compatibility.zip';
        app(BackupCipher::class)->decrypt($target, $plain);
        $this->assertSame(hash_file('sha256', $plain), $result['archive_sha256']);
        $this->assertSame(filesize($plain), $result['archive_bytes']);
    }

    public function test_streamed_archive_discards_partial_output_when_an_input_checksum_changes(): void
    {
        File::ensureDirectoryExists($this->artifactRoot);
        $sql = $this->artifactRoot.'/synthetic.sql';
        file_put_contents($sql, 'changed');
        $target = $this->artifactRoot.'/incomplete.rtb';
        try {
            app(StreamingBackupArchive::class)->create($target, [
                'database_bytes' => 7, 'database_sha256' => str_repeat('0', 64), 'files' => [],
            ], $sql, fn () => $this->fail());
            $this->fail('Changed input must fail.');
        } catch (OperationFailed $error) {
            $this->assertSame('snapshot_changed_or_too_large', $error->getMessage());
        }
        $this->assertFileDoesNotExist($target);
    }

    public function test_stream_producer_failure_and_size_limit_never_leave_a_publishable_ciphertext(): void
    {
        File::ensureDirectoryExists($this->artifactRoot);
        $target = $this->artifactRoot.'/incomplete.rtb';
        foreach (['producer', 'limit'] as $failure) {
            config()->set('tenant_operations.max_archive_bytes', 3);
            try {
                app(BackupCipher::class)->encryptStream($target, function (callable $write) use ($failure): void {
                    $write('abc');
                    if ($failure === 'producer') {
                        throw new OperationFailed('synthetic_producer_failure');
                    }
                    $write('d');
                });
                $this->fail('Producer failure or limit must fail.');
            } catch (OperationFailed $error) {
                $this->assertSame($failure === 'producer' ? 'synthetic_producer_failure' : 'backup_size_limit', $error->getMessage());
            }
            $this->assertFileDoesNotExist($target);
        }
    }
}
