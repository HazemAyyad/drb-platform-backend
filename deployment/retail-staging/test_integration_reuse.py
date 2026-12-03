import json
from pathlib import Path
import subprocess
import unittest
from unittest.mock import patch
import reuse_drbike_integrations as reuse


class IntegrationReuseGuardTest(unittest.TestCase):
    def invoke(self, payload):
        php = Path('C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe')
        if not php.is_file():
            self.skipTest('PHP 8.3 executable unavailable')
        script = "$envelope=json_decode(stream_get_contents(STDIN),true);eval(substr(file_get_contents($argv[1]),5));"
        result = subprocess.run([str(php), '-r', script, str(Path(reuse.__file__).with_suffix('.php'))],
                                input=json.dumps({'payload': payload}), text=True, capture_output=True)
        self.assertEqual(3, result.returncode)
        self.assertNotIn('synthetic-private-secret', result.stdout + result.stderr)
        return json.loads(result.stdout)

    def test_original_and_foreign_releases_are_rejected_before_loading_laravel(self):
        for release in ['/home/u227071417/domains/dr-bike.shop/public_html/dr-bike',
                        '/home/u227071417/retail-platform-staging/releases/../shared',
                        '/home/another-account/retail-platform-staging/releases/current']:
            with self.subTest(release=release):
                self.assertEqual('release_scope_changed', self.invoke({
                    'action': 'apply', 'release': {'private_release': release},
                    'review': 'synthetic-private-secret'})['error'])

    def test_implicit_or_unknown_action_cannot_start_a_binding_operation(self):
        for action in [None, 'save', 'apply-all-stores']:
            self.assertEqual('explicit_binding_action_required', self.invoke({
                'action': action, 'release': {}, 'review': 'synthetic-private-secret'})['error'])

    def test_stale_or_undeployed_sources_fail_before_ssh_credentials_are_read(self):
        manifest = {'source_revision': 'a'*40}
        with patch.object(reuse, 'validate_manifest'), patch.object(reuse, 'git', return_value=b'reviewed'), \
             patch.object(reuse, 'expected_hash', return_value=None), \
             patch.object(reuse.Path, 'read_text', return_value=json.dumps(manifest)), \
             patch.object(reuse.sys, 'argv', ['reuse', '--release', 'manifest.json']), \
             patch.object(reuse.json, 'load', side_effect=AssertionError('Must not read credentials')):
            with self.assertRaisesRegex(ValueError, 'deploy_reviewed_binding_sources_first'):
                reuse.main()


if __name__ == '__main__':
    unittest.main()
