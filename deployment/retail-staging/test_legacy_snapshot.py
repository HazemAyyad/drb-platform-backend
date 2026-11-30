import hashlib
import unittest
from unittest.mock import patch

import legacy_snapshot as snapshot


class AdditionalSchemaSourceTest(unittest.TestCase):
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
