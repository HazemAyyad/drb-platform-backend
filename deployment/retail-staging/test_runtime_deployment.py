import hashlib
import unittest
from unittest.mock import patch
import deploy_runtime as deploy


class RuntimeDeploymentTest(unittest.TestCase):
    def test_only_phase9_source_is_admitted_and_required_boot_paths_are_included(self):
        names = deploy.targets()
        self.assertEqual(33, len(names))
        self.assertIn('app/Http/Controllers/API/PlatformSupportController.php', names)
        self.assertIn('app/Tenancy/Runtime/SupportRealtime.php', names)
        self.assertIn('config/app.php', names)
        self.assertIn('routes/platform_api.php', names)
        self.assertIn('database/platform-migrations/2026_11_24_220000_create_platform_runtime.php', names)
        self.assertFalse(any(n.startswith(('public/', 'storage/', 'vendor/')) or '.env' in n for n in names))

    def test_foreign_release_and_path_traversal_are_rejected(self):
        good = dict(domain=deploy.DOMAIN, public_root=deploy.PUBLIC,
                    private_release=deploy.PRIVATE+'/releases/20261124T083121Z-9cd6ddaa8c44-96485cd2', source_revision='a'*40)
        self.assertEqual(good['private_release'], deploy.validate_manifest(good))
        for field, value in [('domain', 'dr-bike.shop'), ('public_root', deploy.PUBLIC+'/..'),
                             ('private_release', deploy.PRIVATE+'/releases/../original'), ('source_revision', 'main')]:
            with self.subTest(field=field), self.assertRaises(ValueError):
                deploy.validate_manifest({**good, field:value})

    def test_latest_recorded_patch_hash_wins_without_assuming_base_revision(self):
        manifest = dict(source_revision='a'*40, runtime_patches=[dict(files={'routes/api.php':'first'}),
                                                              dict(files={'routes/api.php':'second'})])
        with patch.object(deploy.subprocess, 'run') as command:
            command.return_value.returncode=0
            command.return_value.stdout=b'baseline'
            self.assertEqual('second',deploy.expected_hash(manifest,'routes/api.php'))
            self.assertEqual(hashlib.sha256(b'baseline').hexdigest(),deploy.expected_hash(manifest,'config/app.php'))


if __name__ == '__main__':unittest.main()
