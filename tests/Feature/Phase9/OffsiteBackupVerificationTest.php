<?php

namespace Tests\Feature\Phase9;

use App\Tenancy\Operations\BackupCipher;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once dirname(__DIR__, 3).'/deployment/retail-staging/verify_offsite_backup.php';

class OffsiteBackupVerificationTest extends TestCase
{
    private array $owned = [];

    private Container $previous;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);
        $container->instance('config', new Repository(['tenant_operations' => [
            'backup_key' => base64_encode(str_repeat('k', 32)), 'max_archive_bytes' => 10 * 1024 ** 3,
        ]]));
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->owned) as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                rmdir($path);
            }
        }
        Container::setInstance($this->previous);
        parent::tearDown();
    }

    private function fixture(?callable $change = null): array
    {
        $root = 'F:/retail-platform-build-cache/tenant-backups';
        $id = bin2hex(random_bytes(16));
        $workspace = $root.'/.verify-'.$id;
        mkdir($workspace, 0700);
        $zipPath = $root.'/synthetic-'.$id.'.zip';
        $artifact = $root.'/synthetic-'.$id.'.rtb';
        $this->owned = [$workspace, $zipPath, $artifact];
        $sql = 'Synthetic SQL is only hashed. Never executed.';
        $file = 'Synthetic private file.';
        $manifest = ['format' => 1, 'purpose' => 'unbound_employee_migration_rehearsal',
            'store_id' => '11111111-1111-4111-8111-111111111111', 'table_counts' => ['synthetic' => 0],
            'database_bytes' => strlen($sql), 'database_sha256' => hash('sha256', $sql),
            'files' => ['employee-media/صورة ١.txt' => ['bytes' => strlen($file), 'sha256' => hash('sha256', $file)]]];
        if ($change) {
            $change($manifest);
        }
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL));
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->addFromString('database.sql', $sql);
        $zip->addFromString('files/employee-media/صورة ١.txt', $file);
        $this->assertTrue($zip->close());
        (new BackupCipher)->encrypt($zipPath, $artifact);

        return ['artifact' => $artifact, 'workspace' => $workspace,
            'key' => base64_encode(str_repeat('k', 32)), 'key_sha256' => hash('sha256', str_repeat('k', 32)),
            'archive_bytes' => filesize($zipPath), 'archive_sha256' => hash_file('sha256', $zipPath),
            'artifact_bytes' => filesize($artifact), 'artifact_sha256' => hash_file('sha256', $artifact)];
    }

    public function test_offsite_verification_hashes_every_entry_without_database_or_extraction(): void
    {
        $input = $this->fixture();
        $result = \obVerify($input);
        $this->assertTrue($result['all_entry_hashes_verified']);
        $this->assertFalse($result['database_connection_opened']);
        $this->assertFalse($result['restore_executed']);
        $this->assertSame(1, $result['file_count']);
        $this->assertSame(['.', '..'], scandir($input['workspace']));
    }

    public function test_changed_file_hash_is_rejected_and_plaintext_zip_removed(): void
    {
        $input = $this->fixture(function (&$manifest): void {
            $manifest['files']['employee-media/صورة ١.txt']['sha256'] = str_repeat('0', 64);
        });
        try {
            \obVerify($input);
            $this->fail('Changed entry accepted.');
        } catch (\RuntimeException $error) {
            $this->assertSame('offsite_entry_checksum_changed', $error->getMessage());
        }
        $this->assertSame(['.', '..'], scandir($input['workspace']));
    }

    public function test_another_store_is_rejected_and_plaintext_zip_removed(): void
    {
        $input = $this->fixture(function (&$manifest): void {
            $manifest['store_id'] = '33333333-3333-4333-8333-333333333333';
        });
        try {
            \obVerify($input);
            $this->fail('Another store accepted.');
        } catch (\RuntimeException $error) {
            $this->assertSame('offsite_manifest_scope', $error->getMessage());
        }
        $this->assertSame(['.', '..'], scandir($input['workspace']));
    }

    public function test_remote_plaintext_archive_digest_must_match_the_decrypted_offsite_copy(): void
    {
        $input = $this->fixture();
        $input['archive_sha256'] = str_repeat('0', 64);
        try {
            \obVerify($input);
            $this->fail('Changed plaintext archive digest accepted.');
        } catch (\RuntimeException $error) {
            $this->assertSame('offsite_plaintext_archive_changed', $error->getMessage());
        }
        $this->assertSame(['.', '..'], scandir($input['workspace']));
    }
}
