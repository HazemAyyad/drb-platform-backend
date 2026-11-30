<?php

namespace Tests\Feature\Phase9;

use App\Models\Platform\TenantOperationRun;
use App\Tenancy\Operations\BackupCipher;
use App\Tenancy\Operations\MysqlSnapshot;
use App\Tenancy\Operations\OperationFailed;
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
}
