import json
from pathlib import Path
import subprocess
import unittest
from unittest.mock import patch
import meta_send_activation as activation


class MetaSendActivationTest(unittest.TestCase):
    def test_original_and_other_account_releases_cannot_be_activated(self):
        source = Path(activation.__file__).with_suffix('.php')
        script = "$envelope=json_decode(stream_get_contents(STDIN),true);eval(substr(file_get_contents($argv[1]),5));"
        for release in ['/home/u227071417/domains/dr-bike.shop/public_html/dr-bike', '/home/other/retail-platform-staging/releases/current']:
            result = subprocess.run(['C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe', '-r', script, str(source)],
                input=json.dumps({'payload': {'action': 'apply', 'release': {'private_release': release}, 'review': 'synthetic-private-secret'}}), text=True, capture_output=True)
            self.assertEqual(3, result.returncode)
            self.assertEqual('meta_release_scope_changed', json.loads(result.stdout)['error'])
            self.assertNotIn('synthetic-private-secret', result.stdout + result.stderr)

    def test_undeployed_transport_cannot_read_credentials_or_connect(self):
        with patch.object(activation, 'validate_manifest'), patch.object(activation, 'git', return_value=b'reviewed'), \
             patch.object(activation, 'expected_hash', return_value=None), \
             patch.object(activation.Path, 'read_text', return_value=json.dumps({'source_revision': 'a'*40})), \
             patch.object(activation.sys, 'argv', ['activation', '--release', 'manifest.json']), \
             patch.object(activation.json, 'load', side_effect=AssertionError('Must not read credentials')):
            with self.assertRaisesRegex(ValueError, 'deploy_reviewed_binding_sources_first'):
                activation.main()


if __name__ == '__main__':
    unittest.main()
