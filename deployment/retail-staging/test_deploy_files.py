import importlib.util
import io
import json
import os
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location('deploy_files', ROOT/'deploy_files.py')
deploy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(deploy)


class StagingBoundaries(unittest.TestCase):
    def archive(self, path, extra=None):
        with tarfile.open(path, 'w:gz') as bundle:
            for name in ['artisan', 'composer.json', 'composer.lock', 'public/index.php']:
                member = tarfile.TarInfo(name)
                member.size = 2
                bundle.addfile(member, io.BytesIO(b'{}'))
            if extra:
                bundle.addfile(extra, io.BytesIO(b'x'*extra.size))

    def test_archive_rejects_traversal_secrets_database_copies_and_links(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp)/'source.tar.gz'
            self.archive(path)
            self.assertEqual(64, len(deploy.validate_archive(path)))
            for name in ['../doctor-bike/.env', '/etc/passwd', '.env', 'app/.env.production', 'database/original.sql', 'storage/app/private.db']:
                with self.subTest(name=name):
                    member = tarfile.TarInfo(name)
                    member.size = 1
                    self.archive(path, member)
                    with self.assertRaises(ValueError):
                        deploy.validate_archive(path)
            link = tarfile.TarInfo('app/linked')
            link.type = tarfile.SYMTYPE
            link.linkname = '/home/u227071417/domains/dr-bike.shop/public_html/dr-bike'
            self.archive(path, link)
            with self.assertRaises(ValueError):
                deploy.validate_archive(path)

    def test_gate_stays_closed_without_booting_application_and_blocks_private_paths(self):
        php = os.environ.get('RETAIL_PHP_BINARY')
        if not php:
            self.skipTest('Set RETAIL_PHP_BINARY for the standalone PHP gate checks')
        with tempfile.TemporaryDirectory() as tmp:
            private = Path(tmp)/'private'
            release = private/'releases'/'test-release'
            (release/'vendor').mkdir(parents=True)
            (release/'public').mkdir()
            (release/'vendor/autoload.php').write_text('<?php throw new Exception("Must not boot");')
            (release/'public/index.php').write_text('<?php throw new Exception("Must not run");')
            entry = Path(tmp)/'index.php'
            text = (ROOT/'index.php').read_text().replace('__PRIVATE_ROOT__', private.as_posix()).replace('__RELEASE_PATH__', release.as_posix()).replace('__SOURCE_REVISION__', 'a'*40)
            entry.write_text(text)
            for route, status, code in [('/', 503, 'platform_setup_pending'), ('/api/platform/me', 503, 'platform_setup_pending'), ('/api/platform/public/stores/store-a/bootstrap', 503, 'platform_setup_pending'), ('/.env', 404, 'not_found'), ('/vendor/autoload.php', 404, 'not_found'), ('/bootstrap/app.php', 404, 'not_found')]:
                command = '$_SERVER["REQUEST_URI"]='+json.dumps(route)+'; register_shutdown_function(function(){fwrite(STDERR,(string)http_response_code());}); require '+json.dumps(entry.as_posix())+';'
                response = subprocess.run([php, '-r', command], capture_output=True, text=True, check=True)
                self.assertEqual(str(status), response.stderr)
                self.assertEqual(code, json.loads(response.stdout)['code'])
            command = '$_SERVER["REQUEST_URI"]="/deployment-health"; require '+json.dumps(entry.as_posix())+';'
            response = subprocess.run([php, '-r', command], capture_output=True, text=True, check=True)
            health = json.loads(response.stdout)
            self.assertTrue(health['dependencies_present'])
            self.assertFalse(health['application_active'])
            self.assertNotIn(str(private), response.stdout)
            (private/'shared').mkdir()
            (release/'.env').write_text('APP_ENV=staging')
            activation = {'schema': 1, 'domain': 'retail-platform.dr-bike.shop',
                          'revision': 'a'*40, 'release': release.name}
            (private/'shared/active-release.json').write_text(json.dumps(activation))
            response = subprocess.run([php, '-r', command], capture_output=True, text=True, check=True)
            self.assertTrue(json.loads(response.stdout)['application_active'])
            self.assertEqual('', response.stderr)
            (release/'public/index.php').write_text('<?php echo json_encode(["delegated"=>true]);')
            api_command = '$_SERVER["REQUEST_URI"]="/api/platform/public/stores/store-a/bootstrap"; require '+json.dumps(entry.as_posix())+';'
            delegated = subprocess.run([php, '-r', api_command], capture_output=True, text=True, check=True)
            self.assertTrue(json.loads(delegated.stdout)['delegated'])
            links_command = '$_SERVER["REQUEST_URI"]="/.well-known/assetlinks.json"; require '+json.dumps(entry.as_posix())+';'
            missing = subprocess.run([php, '-r', links_command], capture_output=True, text=True, check=True)
            self.assertEqual('app_links_not_configured', json.loads(missing.stdout)['code'])
            associations = {'schema': 1, 'domain': 'retail-platform.dr-bike.shop', 'applications': [
                {'store_id': '11111111-1111-4111-8111-111111111111', 'android_id': 'com.retailplatform.preview.storea', 'sha256_cert_fingerprints': [':'.join(['AA']*32)]},
                {'store_id': '33333333-3333-4333-8333-333333333333', 'android_id': 'com.retailplatform.preview.altamayoz', 'sha256_cert_fingerprints': [':'.join(['BB']*32)]}]}
            association_path = private/'shared/android-app-links.json'
            association_path.write_text(json.dumps(associations))
            valid = subprocess.run([php, '-r', links_command], capture_output=True, text=True, check=True)
            self.assertEqual(2, len(json.loads(valid.stdout)))
            self.assertEqual('com.retailplatform.preview.storea', json.loads(valid.stdout)[0]['target']['package_name'])
            associations['applications'][0]['android_id'] = 'com.mahm.doctor_bike'
            association_path.write_text(json.dumps(associations))
            invalid = subprocess.run([php, '-r', links_command], capture_output=True, text=True, check=True)
            self.assertEqual('app_links_not_configured', json.loads(invalid.stdout)['code'])
            activation['domain'] = 'dr-bike.shop'
            (private/'shared/active-release.json').write_text(json.dumps(activation))
            response = subprocess.run([php, '-r', command], capture_output=True, text=True, check=True)
            self.assertFalse(json.loads(response.stdout)['application_active'])


if __name__ == '__main__':
    unittest.main()
