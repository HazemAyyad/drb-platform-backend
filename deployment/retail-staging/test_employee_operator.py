import hashlib
import json
import unittest
from unittest.mock import patch
import employee_operator as employee


class EmployeeOperatorTest(unittest.TestCase):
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


if __name__=='__main__': unittest.main()
