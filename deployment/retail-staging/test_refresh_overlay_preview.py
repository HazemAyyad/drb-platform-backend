import json
from pathlib import Path
import subprocess
import unittest


class OverlayPreviewGuardTest(unittest.TestCase):
    def invoke(self, payload):
        operator = Path(__file__).with_name('refresh_overlay_preview.php').as_posix()
        result = subprocess.run([
            'C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe', '-r',
            "$envelope=json_decode(stream_get_contents(STDIN),true);require '"+operator+"';",
        ], input=json.dumps(dict(payload=payload)), text=True, capture_output=True)
        self.assertEqual(3, result.returncode)
        self.assertNotIn('synthetic-private-password', result.stdout + result.stderr)
        return json.loads(result.stdout)['error']

    def test_mutation_actions_rejected_before_database_or_release_access(self):
        for action in ['apply', 'import', 'schema-apply', 'cutover']:
            self.assertEqual('read_only_review_required', self.invoke(dict(action=action)))

    def test_original_current_and_other_shop_credentials_rejected_before_connection(self):
        for name in ['u227071417_dr_bike', 'u227071417_rp_drbike_new', 'u227071417_rp_tamayoz', 'u227071417_rp_central']:
            self.assertEqual('independent_review_credentials_required', self.invoke(dict(action='preview', database=dict(
                name=name, username=name, password='synthetic-private-password'))))

    def test_unapproved_release_rejected_before_database_connection(self):
        self.assertEqual('review_scope_changed', self.invoke(dict(action='preview', database=dict(
            name='u227071417_rp_drbike_next', username='u227071417_rp_drbike_next', password='synthetic-private-password'),
            release=dict(private_release='/home/u227071417/domains/dr-bike.shop/public_html/dr-bike'))))


if __name__ == '__main__':
    unittest.main()
