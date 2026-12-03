import hashlib
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch
import refresh_quarantine as refresh


class RefreshQuarantineTest(unittest.TestCase):
    def test_modified_archive_and_active_database_targets_are_rejected_before_ssh(self):
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/test-temp') as temporary:
            root = Path(temporary)
            archive = root/'validated.sql.gz'
            archive.write_bytes(b'synthetic validated bytes')
            digest = hashlib.sha256(archive.read_bytes()).hexdigest()
            plan = dict(purpose='reviewed_final_refresh', target_database=refresh.DATABASE,
                        source_sha256='a'*64, artifact_sha256=digest)
            manifest = dict(purpose='quarantined_legacy_snapshot', source_sha256='a'*64,
                            gzip_sha256=digest, gzip_bytes=archive.stat().st_size)
            (root/'refresh-plan.json').write_text(json.dumps(plan))
            (root/'source-manifest.json').write_text(json.dumps(manifest))
            self.assertEqual(refresh.DATABASE, refresh.artifacts(root)[0]['target_database'])
            archive.write_bytes(b'synthetic corrupted bytes')
            with self.assertRaisesRegex(ValueError, 'validated_refresh_archive_changed'):
                refresh.artifacts(root)
            for database in ['u227071417_dr_bike', 'u227071417_rp_drbike_new', 'u227071417_rp_tamayoz', 'u227071417_rp_central']:
                plan['target_database'] = database
                (root/'refresh-plan.json').write_text(json.dumps(plan))
                with self.assertRaisesRegex(ValueError, 'reviewed_independent_refresh_required'):
                    refresh.artifacts(root)

    def test_server_operator_rejects_original_credentials_before_any_database_connection(self):
        php = 'C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe'
        source = Path(refresh.__file__).with_suffix('.php')
        for database in ['u227071417_dr_bike', 'u227071417_rp_drbike_new', 'u227071417_rp_tamayoz']:
            result = subprocess.run([php, str(source)], input=json.dumps(dict(action='import', database=dict(
                name=database, username=database, password='synthetic-private-password'))), text=True, capture_output=True)
            self.assertEqual(3, result.returncode)
            self.assertEqual('independent_refresh_database_required', json.loads(result.stdout)['error'])
            self.assertNotIn('synthetic-private-password', result.stdout + result.stderr)

    def test_library_mode_does_not_open_a_database_or_read_stdin(self):
        php = 'C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe'
        source = Path(refresh.__file__).with_suffix('.php').as_posix()
        result = subprocess.run([php, '-r', "define('FQ_LIBRARY_ONLY',true);require '"+source+"';echo FQ_DATABASE;"], text=True, capture_output=True)
        self.assertEqual(0, result.returncode)
        self.assertEqual(refresh.DATABASE, result.stdout)

    def test_schema_cannot_start_with_a_missing_or_stale_deployed_migration(self):
        names = ['database/migrations/2026_11_20_'+str(i + 1).zfill(6)+'_synthetic.php' for i in range(24)]
        digest = hashlib.sha256(b'reviewed migration').hexdigest()
        def git(*args):
            return '\n'.join(names).encode() if args[0] == 'ls-tree' else b'reviewed migration'
        with patch.object(refresh, 'git', side_effect=git), patch.object(refresh, 'expected_hash', return_value=digest):
            self.assertEqual(24, len(refresh.migration_sources({})))
        with patch.object(refresh, 'git', side_effect=git), patch.object(refresh, 'expected_hash', return_value=None):
            with self.assertRaisesRegex(ValueError, 'deploy_exact_refresh_migrations_first'):
                refresh.migration_sources({})
        with patch.object(refresh, 'git', return_value='\n'.join(names[:-1]).encode()):
            with self.assertRaisesRegex(ValueError, 'refresh_migration_scope_requires_review'):
                refresh.migration_sources({})


if __name__ == '__main__':
    unittest.main()
