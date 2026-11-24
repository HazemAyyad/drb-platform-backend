import json
import os
from pathlib import Path
import subprocess
import unittest

from deploy_files import PRIVATE, PUBLIC, DOMAIN
from seed_device_engagement import validate_manifest


class DeviceEngagementBoundaries(unittest.TestCase):
    def manifest(self):
        return {'domain': DOMAIN, 'public_root': PUBLIC,
                'private_release': PRIVATE+'/releases/20261124T083121Z-9cd6ddaa8c44-96485cd2'}

    def test_only_exact_staging_domain_public_path_and_release_pattern_are_allowed(self):
        valid = self.manifest()
        self.assertEqual(valid['private_release'], validate_manifest(valid))
        for key, value in [('domain', 'dr-bike.shop'), ('public_root', PUBLIC+'/../doctor-bike'),
                           ('private_release', '/home/u227071417/domains/dr-bike.shop/public_html'),
                           ('private_release', PRIVATE+'/releases/../shared'),
                           ('private_release', valid['private_release']+'/extra')]:
            with self.subTest(key=key, value=value):
                with self.assertRaises(ValueError):
                    validate_manifest({**valid, key: value})

    def test_cli_rejects_an_unclaimed_release_before_booting_laravel(self):
        php = os.environ.get('RETAIL_PHP_BINARY')
        if not php:
            self.skipTest('Set RETAIL_PHP_BINARY for the standalone CLI guard check')
        source = Path(__file__).with_name('seed_device_engagement.php')
        response = subprocess.run([php, str(source)], input=json.dumps({'release': {
            'private_release': 'C:/laragon/www/doctor-bike'}}), capture_output=True, text=True)
        self.assertEqual(2, response.returncode)
        self.assertEqual('release_scope', json.loads(response.stdout)['error'])
        self.assertEqual('', response.stderr)


if __name__ == '__main__':
    unittest.main()
