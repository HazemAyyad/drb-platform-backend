import json
from pathlib import Path
import subprocess
import unittest


PHP = 'C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe'
SOURCE = Path(__file__).with_name('refresh_media_delta.php').as_posix()


class MediaDeltaGuardTest(unittest.TestCase):
    def run_php(self, body, data=None):
        result = subprocess.run([PHP, '-r', "define('RM_LIBRARY_ONLY',true);require '"+SOURCE+"';"+body],
                                input=json.dumps(data), text=True, capture_output=True)
        self.assertEqual(0, result.returncode, result.stderr)
        return json.loads(result.stdout)

    def test_encoded_traversal_external_hosts_and_executable_schemes_are_denied(self):
        result = self.run_php("$a=json_decode(stream_get_contents(STDIN),true);echo json_encode(array_map(fn($v)=>rmPath($v),$a));", [
            '../secret.png', 'x/%2e%2e/secret.png', 'x%5csecret.png', 'x/%00image.png',
            'https://elsewhere.test/photo.jpg', 'file:///etc/photo.jpg', 'php://filter/photo.jpg',
        ])
        self.assertEqual([None]*7, result)

    def test_nested_media_preserves_folder_hints_and_ignores_profile_metadata(self):
        result = self.run_php("$p=[];$s=['inline'=>0,'external'=>0,'rejected'=>0];rmValues(json_decode(stream_get_contents(STDIN),true),'AssetsMedia',$p,$s);echo json_encode(['paths'=>array_keys($p),'stats'=>$s]);", {
            'images': ['a.jpg'], 'videos': ['b.mp4'], 'title': 'not-a-file.jpg',
            'extra': {'url': 'https://elsewhere.test/external.jpg'},
        })
        self.assertEqual(['AssetsMedia/images/a.jpg', 'AssetsMedia/videos/b.mp4'], result['paths'])
        self.assertEqual(1, result['stats']['external'])

    def test_copy_cannot_be_requested_through_an_unrecognized_action(self):
        result = subprocess.run([PHP, '-r', "$envelope=['payload'=>['media_action'=>'apply']];require '"+SOURCE+"';"], text=True, capture_output=True)
        self.assertEqual(3, result.returncode)
        self.assertEqual('explicit_media_delta_action_required', json.loads(result.stdout)['error'])


if __name__ == '__main__':
    unittest.main()
