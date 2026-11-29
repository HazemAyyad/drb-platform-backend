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

    def test_completion_sources_exclude_dependencies_and_preserve_the_latest_remote_baseline(self):
        manifest = dict(source_revision='a'*40)
        def command(*args):
            if args[:2] == ('diff', '--name-only'):
                return b'' if 'composer.json' in args else b'app/New.php\nroutes/api.php\n'
            return b'new' if args[-1].endswith('app/New.php') else b'already-deployed'
        with patch.object(deploy, 'git', side_effect=command), patch.object(deploy, 'expected_hash', side_effect=lambda m,n: None if n=='app/New.php' else hashlib.sha256(b'already-deployed').hexdigest()):
            self.assertEqual(['app/New.php'], deploy.completion_targets(manifest,'b'*40))
        with patch.object(deploy, 'git', return_value=b'composer.lock\n'), self.assertRaises(ValueError):
            deploy.completion_targets(manifest,'b'*40)

    def test_completion_rejects_unexpected_and_deleted_paths_before_connecting(self):
        for name in ['app/../.env', 'bootstrap/cache/config.php', 'resources/views/file.js', '/app/Outside.php']:
            def command(*args):
                return b'' if 'composer.json' in args else name.encode()
            with self.subTest(path=name), patch.object(deploy,'git',side_effect=command), self.assertRaises(ValueError):
                deploy.completion_targets(dict(source_revision='a'*40),'b'*40)

    def test_new_dependencies_are_promoted_before_active_routes_and_providers(self):
        changes={'routes/api.php':(b'old',b'new'), 'app/Http/Controllers/API/New.php':(b'old',b'new'),
                 'app/Services/New.php':(None,b'new'), 'app/Providers/AppServiceProvider.php':(b'old',b'new')}
        order=deploy.promotion_order(changes)
        self.assertEqual('app/Services/New.php',order[0])
        self.assertLess(order.index('app/Http/Controllers/API/New.php'),order.index('app/Providers/AppServiceProvider.php'))
        self.assertEqual('routes/api.php',order[-1])

    def test_deleted_committed_source_requires_review(self):
        def command(*args):
            if args[0] == 'diff':
                return b'' if 'composer.json' in args else b'app/Removed.php\n'
            raise deploy.subprocess.CalledProcessError(128,args)
        with patch.object(deploy,'git',side_effect=command), self.assertRaisesRegex(ValueError,'source_deletion_requires_review'):
            deploy.completion_targets(dict(source_revision='a'*40),'b'*40)

    def test_focused_promotion_does_not_read_or_ship_other_runtime_files(self):
        chosen='app/Services/Platform/EmployeePrivateMedia.php'
        def command(*args):
            if args[0]=='diff': return b'' if 'composer.json' in args else (chosen+'\napp/Other.php\n').encode()
            self.assertEqual('b'*40+':'+chosen,args[-1]); return b'new'
        with patch.object(deploy,'git',side_effect=command),patch.object(deploy,'expected_hash',return_value=None):
            self.assertEqual([chosen],deploy.completion_targets(dict(source_revision='a'*40),'b'*40,{chosen}))


if __name__ == '__main__':unittest.main()
