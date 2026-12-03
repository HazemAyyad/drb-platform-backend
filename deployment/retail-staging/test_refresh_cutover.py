import json
from pathlib import Path
import subprocess
import unittest


class CutoverGuardTest(unittest.TestCase):
    def invoke(self, payload):
        source = Path(__file__).with_name('refresh_cutover.php').as_posix()
        result = subprocess.run(['C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe','-r',
            "$envelope=json_decode(stream_get_contents(STDIN),true);require '"+source+"';"],
            input=json.dumps(dict(payload=payload)),text=True,capture_output=True)
        self.assertEqual(3,result.returncode)
        return json.loads(result.stdout)

    def test_unrecognized_actions_fail_before_loading_credentials(self):
        for action in ['import','delete','rollback']:
            self.assertEqual('explicit_cutover_action_required',self.invoke(dict(cutover_action=action))['error'])

    def test_source_freeze_must_be_explicit_boolean(self):
        for value in [False,None,1,'true']:
            result = self.invoke(dict(cutover_action='apply',source_frozen=value))
            self.assertEqual('confirmed_source_freeze_required',result['error'])
            self.assertFalse(result['application_bound'])


if __name__ == '__main__':
    unittest.main()
