import base64
from pathlib import Path
import tempfile
import unittest
import private_backup_key as keys


class PrivateBackupKeyTest(unittest.TestCase):
    def test_roundtrip_is_protected_and_a_different_key_cannot_overwrite_it(self):
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/test-temp') as directory:
            target=Path(directory)/'synthetic.dpapi'
            secret=base64.b64encode(bytes(range(32))).decode()
            digest=keys.protect(secret,target)
            self.assertNotIn(secret,target.read_text(encoding='utf-8'))
            self.assertEqual(secret,keys.load(target))
            before=target.read_bytes()
            self.assertEqual(digest,keys.protect(secret,target))
            with self.assertRaisesRegex(ValueError,'protected_backup_key_mismatch'):
                keys.protect(base64.b64encode(b'x'*32).decode(),target)
            self.assertEqual(before,target.read_bytes())

    def test_malformed_or_missing_keys_are_rejected(self):
        for value in ['not-a-key',base64.b64encode(b'short').decode()]:
            with self.assertRaisesRegex(ValueError,'invalid_backup_key'):
                keys.validate(value)
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/test-temp') as directory:
            with self.assertRaisesRegex(ValueError,'protected_backup_key_required'):
                keys.load(Path(directory)/'missing.dpapi')


if __name__=='__main__': unittest.main()
