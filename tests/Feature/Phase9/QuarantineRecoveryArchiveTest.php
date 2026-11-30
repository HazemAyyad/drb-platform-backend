<?php

namespace {
    function lsAssert(bool $condition, string $code): void
    {
        if (! $condition) {
            throw new \RuntimeException($code);
        }
    }

    require_once dirname(__DIR__, 3).'/deployment/retail-staging/snapshot_recovery.php';
}

namespace Tests\Feature\Phase9 {
    use Illuminate\Support\Facades\File;
    use Illuminate\Support\Str;
    use Tests\Support\Phase8MemoryTestCase;
    use ZipArchive;

    class QuarantineRecoveryArchiveTest extends Phase8MemoryTestCase
    {
        private function fixture(string $entry='employee-media/AdminEmployeeTasksImages/proof ٢٠٢٦.png'): array
        {
            $root='F:/retail-platform-build-cache/backup-artifact-tests/'.Str::uuid();
            File::ensureDirectoryExists($root);
            $sql='Synthetic SQL bytes only. Never executed.';
            $media='Synthetic private media';
            $manifest=['database_bytes'=>strlen($sql),'database_sha256'=>hash('sha256',$sql),
                'files'=>[$entry=>['bytes'=>strlen($media),'sha256'=>hash('sha256',$media)]]];
            $zip=new ZipArchive;
            $this->assertTrue($zip->open($root.'/test.zip',ZipArchive::CREATE|ZipArchive::EXCL));
            $zip->addFromString('database.sql',$sql);
            $zip->addFromString('files/'.$entry,$media);
            $zip->addFromString('manifest.json',json_encode($manifest));
            $zip->close();
            $this->assertTrue($zip->open($root.'/test.zip'));

            return [$zip,$root,$manifest];
        }

        public function test_every_entry_is_hashed_before_rehearsal_and_extraction_preserves_old_filenames(): void
        {
            [$zip,$root,$manifest]=$this->fixture();
            try {
                \lsRecoveryZip($zip,$manifest);
                $this->assertDirectoryDoesNotExist($root.'/restored');
                \lsRecoveryZip($zip,$manifest,$root.'/restored');
                $this->assertSame('Synthetic SQL bytes only. Never executed.',file_get_contents($root.'/restored/database.sql'));
                foreach($manifest['files'] as $name=>$metadata) {
                    $this->assertSame($metadata['sha256'],hash_file('sha256',$root.'/restored/files/'.$name));
                }
            } finally {$zip->close();}
        }

        public function test_bad_hash_or_traversal_is_rejected_without_executing_or_extracting_sql(): void
        {
            [$zip,$root,$manifest]=$this->fixture();
            $manifest['database_sha256']=str_repeat('0',64);
            try {
                try {\lsRecoveryZip($zip,$manifest);$this->fail('Tampered entry accepted.');}
                catch(\RuntimeException $error){$this->assertSame('backup_entry_checksum_changed',$error->getMessage());}
                $this->assertFileDoesNotExist($root.'/database.sql');
            } finally {$zip->close();}
            [$zip,$root,$manifest]=$this->fixture('employee-media/../../outside.png');
            try {
                try {\lsRecoveryZip($zip,$manifest,$root.'/restored');$this->fail('Traversal accepted.');}
                catch(\RuntimeException $error){$this->assertSame('private_archive_name_required',$error->getMessage());}
                $this->assertDirectoryDoesNotExist($root.'/restored');
            } finally {$zip->close();}
        }
    }
}
