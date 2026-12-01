import hashlib
import io
import json
from pathlib import Path
import stat
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch,MagicMock

import legacy_snapshot as snapshot


class AdditionalSchemaSourceTest(unittest.TestCase):
    def test_operator_embeds_the_hash_of_its_exact_private_recovery_library(self):
        source,helper,digest=snapshot.operator_sources()
        self.assertEqual(hashlib.sha256(helper).hexdigest(),digest)
        self.assertNotIn(b'__RECOVERY_HASH__',source)
        self.assertIn(digest.encode(),source)

    def test_operator_embeds_exact_media_code_without_a_second_php_opening_tag(self):
        media=Path(snapshot.__file__).with_name('snapshot_media.php').read_bytes()
        source,_,_=snapshot.operator_sources()
        self.assertIn(b'// media-helper-sha256:'+hashlib.sha256(media).hexdigest().encode(),source)
        self.assertIn(media[5:],source)
        self.assertNotIn(b'// __MEDIA_FUNCTIONS__',source)
        self.assertEqual(1,source.count(b'<?php'))

    def test_media_preparation_requires_exact_deployed_gateway_bodies(self):
        digest=hashlib.sha256(b'reviewed').hexdigest()
        with patch.object(snapshot,'git',return_value=b'reviewed'),patch.object(snapshot,'expected_hash',return_value=digest):
            self.assertEqual(5,len(snapshot.media_sources({})))
        with patch.object(snapshot,'git',return_value=b'changed'),patch.object(snapshot,'expected_hash',return_value=digest):
            with self.assertRaisesRegex(ValueError,'deploy_exact_media_contract_first'):
                snapshot.media_sources({})

    def test_recovery_requires_all_three_exact_deployed_implementations(self):
        digest=hashlib.sha256(b'reviewed').hexdigest()
        with patch.object(snapshot,'git',return_value=b'reviewed'),patch.object(snapshot,'expected_hash',return_value=digest):
            self.assertEqual(3,len(snapshot.recovery_sources({})))
        with patch.object(snapshot,'git',return_value=b'unreviewed'),patch.object(snapshot,'expected_hash',return_value=digest):
            with self.assertRaisesRegex(ValueError,'deploy_exact_recovery_source_first'):
                snapshot.recovery_sources({})

    def test_offsite_copy_must_match_its_verified_ciphertext_without_overwriting_other_data(self):
        data=b'opaque encrypted backup fixture'
        report={'database':snapshot.DATABASE,'archive_authenticated':True,'all_entry_hashes_verified':True,
                'artifact_bytes':len(data),'artifact_sha256':hashlib.sha256(data).hexdigest()}
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/tenant-backups') as directory:
            target=Path(directory)/'backup.rtb'
            sftp=MagicMock();sftp.lstat.return_value=SimpleNamespace(st_mode=stat.S_IFREG|0o600,st_size=len(data))
            sftp.normalize.side_effect=lambda value:value
            ssh=MagicMock();output=io.BytesIO(data);output.channel=MagicMock();output.channel.recv_exit_status.return_value=0
            ssh.exec_command.return_value=(MagicMock(),output,MagicMock())
            with patch.object(snapshot,'LOCAL_RECOVERY',target),patch('sys.stdout',new=io.StringIO()):
                snapshot.download_recovery(sftp,report,ssh)
                self.assertTrue(report['local_copy_verified'])
                self.assertEqual(data,target.read_bytes())
                snapshot.download_recovery(sftp,report,ssh)
                self.assertEqual(1,ssh.exec_command.call_count)
                self.assertIn('/shared/legacy-drbike-20261130/precutover-backup.rtb',ssh.exec_command.call_args.args[0])
                target.write_bytes(b'preserve this different file')
                with self.assertRaisesRegex(ValueError,'existing_recovery_copy_changed'):
                    snapshot.download_recovery(sftp,report,ssh)
                self.assertEqual(b'preserve this different file',target.read_bytes())

    def test_only_exact_pending_committed_and_deployed_migration_bodies_are_accepted(self):
        paths=['database/migrations/2026_pending_'+str(i)+'.php' for i in range(21)]
        digest=hashlib.sha256(b'reviewed-source').hexdigest()
        def git(*args):
            return ('\n'.join(paths)).encode() if args[0]=='ls-tree' else b'reviewed-source'
        with patch.object(snapshot,'validate_manifest'),patch.object(snapshot,'git',side_effect=git),patch.object(snapshot,'expected_hash',return_value=digest):
            result=snapshot.schema_payload({'migrations':[]},{})
            self.assertEqual(21,len(result))
            self.assertEqual({digest},set(result.values()))

    def test_an_undeployed_migration_is_rejected_before_ssh_or_database_access(self):
        paths=['database/migrations/pending_'+str(i)+'.php' for i in range(21)]
        def git(*args): return '\n'.join(paths).encode() if args[0]=='ls-tree' else b'changed-source'
        with patch.object(snapshot,'validate_manifest'),patch.object(snapshot,'git',side_effect=git),patch.object(snapshot,'expected_hash',return_value='0'*64):
            with self.assertRaisesRegex(ValueError,'deploy_exact_additional_migration_first'):
                snapshot.schema_payload({'migrations':[]},{})

    def test_unreviewed_additional_migrations_cannot_be_applied_implicitly(self):
        with patch.object(snapshot,'validate_manifest'),patch.object(snapshot,'git',return_value=b'database/migrations/unreviewed.php'):
            with self.assertRaisesRegex(ValueError,'review_exact_additional_migrations'):
                snapshot.schema_payload({'migrations':[]},{})


if __name__=='__main__': unittest.main()
