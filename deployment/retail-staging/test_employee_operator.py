import hashlib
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


if __name__=='__main__': unittest.main()
