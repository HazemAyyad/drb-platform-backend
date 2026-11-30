import hashlib
import json
import io
from pathlib import Path
import stat
import tempfile
from types import SimpleNamespace
import uuid
import unittest
from unittest.mock import patch, MagicMock
import employee_operator as employee


class EmployeeOperatorTest(unittest.TestCase):
    def test_notification_preflight_requires_the_exact_twenty_four_deployed_sources(self):
        names=['app/Part'+str(i)+'.php' for i in range(24)]
        digest=hashlib.sha256(b'reviewed').hexdigest()
        def git(*args): return '\n'.join(names+['architecture/report.md']).encode() if args[0]=='diff' else b'reviewed'
        with patch.object(employee,'git',side_effect=git),patch.object(employee,'expected_hash',return_value=digest):
            self.assertEqual(24,len(employee.notification_payload({})))
        with patch.object(employee,'git',side_effect=git),patch.object(employee,'expected_hash',return_value='0'*64):
            with self.assertRaisesRegex(ValueError,'deploy_notification_sources_first'):
                employee.notification_payload({})

    def test_all_six_migrations_must_match_the_last_recorded_staged_source(self):
        digest=hashlib.sha256(b'reviewed source').hexdigest()
        files={'database/migrations/'+name+'.php':digest for name in employee.EMPLOYEE_MIGRATIONS}
        manifest={'runtime_patches':[{'files':{path:'old' for path in files}}, {'files':files}]}
        with patch.object(employee,'git',return_value=b'reviewed source'):
            self.assertEqual(dict.fromkeys(employee.EMPLOYEE_MIGRATIONS,digest),employee.migration_payload(manifest))
            manifest['runtime_patches'].append({'files':{next(iter(files)):'changed'}})
            with self.assertRaisesRegex(ValueError,'stage_exact_schema_source_first'):
                employee.migration_payload(manifest)

    def test_unstaged_migration_source_cannot_reach_the_ssh_connection(self):
        with patch.object(employee,'git',return_value=b'reviewed source'), self.assertRaises(ValueError):
            employee.migration_payload({'runtime_patches':[]})

    def test_backup_configuration_refuses_a_source_not_deployed_at_its_exact_hash(self):
        digest=hashlib.sha256(b'reviewed backup code').hexdigest()
        with patch.object(employee,'git',return_value=b'reviewed backup code'), patch.object(employee,'expected_hash',return_value=digest):
            self.assertEqual(dict.fromkeys(employee.BACKUP_SOURCES,digest),employee.backup_payload({}))
        with patch.object(employee,'git',return_value=b'new not deployed'), patch.object(employee,'expected_hash',return_value=digest):
            with self.assertRaisesRegex(ValueError,'deploy_exact_backup_source_first'):
                employee.backup_payload({})

    def test_secret_key_is_removed_before_serializing_the_operator_report(self):
        secret='synthetic-secret-that-must-not-appear-in-output'
        with patch('private_backup_key.protect',return_value='safe-fingerprint') as protect:
            report=employee.protect_private_response({'_backup_key':secret,'action':'configure-backup'},'configure-backup',0)
            protect.assert_called_once_with(secret)
            self.assertNotIn(secret,json.dumps(report))
            self.assertNotIn('_backup_key',report)
            self.assertEqual('safe-fingerprint',report['backup_key_local_sha256'])
        for action,code in [('backup',0),('configure-backup',3)]:
            with self.assertRaisesRegex(ValueError,'unexpected_private_key_response'):
                employee.protect_private_response({'_backup_key':secret},action,code)

    def test_encrypted_downloads_are_scoped_verified_and_reused_without_overwrite(self):
        data=b'synthetic opaque encrypted backup'
        report={'runs':{role:{'id':str(uuid.uuid4()),'status':'succeeded','verification':{'archive_verified':True},
                             'artifact_bytes':len(data),'artifact_sha256':hashlib.sha256(data).hexdigest()}
                        for role in employee.BACKUP_STORES}}
        sftp=MagicMock()
        sftp.normalize.side_effect=lambda path:path
        sftp.lstat.return_value=SimpleNamespace(st_mode=stat.S_IFREG|0o600)
        sftp.open.side_effect=lambda *args,**kwargs:io.BytesIO(data)
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/test-temp') as directory:
            root=Path(directory).resolve()
            self.assertTrue(root.is_relative_to(Path('F:/retail-platform-build-cache/test-temp').resolve()))
            employee.download_backups(sftp,report,'/private/retail-release',root)
            for run in report['runs'].values():
                self.assertTrue(run['local_copy_verified'])
                self.assertEqual(data,Path(run['local_encrypted_copy']).read_bytes())
            employee.download_backups(sftp,report,'/private/retail-release',root)
            self.assertEqual(2,sftp.open.call_count)
            first=next(iter(report['runs'].values()))
            Path(first['local_encrypted_copy']).write_bytes(b'changed local copy')
            with self.assertRaisesRegex(ValueError,'existing_backup_copy_mismatch'):
                employee.download_backups(sftp,report,'/private/retail-release',root)

    def test_backup_ciphertext_must_match_its_recorded_hash_before_publication(self):
        data=b'opaque test backup'
        report={'runs':{role:{'id':str(uuid.uuid4()),'status':'succeeded','verification':{'archive_verified':True},
                             'artifact_bytes':len(data),'artifact_sha256':'0'*64}
                        for role in employee.BACKUP_STORES}}
        sftp=MagicMock()
        sftp.normalize.side_effect=lambda path:path
        sftp.lstat.return_value=SimpleNamespace(st_mode=stat.S_IFREG|0o600)
        sftp.open.side_effect=lambda *args,**kwargs:io.BytesIO(data)
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/test-temp') as directory:
            root=Path(directory).resolve()
            self.assertTrue(root.is_relative_to(Path('F:/retail-platform-build-cache/test-temp').resolve()))
            with self.assertRaisesRegex(ValueError,'downloaded_backup_checksum_mismatch'):
                employee.download_backups(sftp,report,'/private/retail-release',root)
            self.assertEqual([],list(root.glob('*.rtb')))


if __name__=='__main__': unittest.main()
