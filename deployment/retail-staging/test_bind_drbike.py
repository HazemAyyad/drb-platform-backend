import hashlib
from pathlib import Path
import re
import subprocess
import unittest

import bind_drbike as binding
import legacy_snapshot


class SnapshotBindingTest(unittest.TestCase):
    def test_owner_extension_is_embedded_before_the_cli_entry(self):
        source = Path(binding.__file__).with_suffix('.php').read_bytes()
        helper = Path(binding.__file__).with_name('bound_owner.php').read_bytes()
        self.assertEqual(1, source.count(b'// __OWNER_FUNCTIONS__'))
        combined = source.replace(b'// __OWNER_FUNCTIONS__', helper[5:])
        self.assertEqual(1, combined.count(b'<?php'))
        self.assertLess(combined.index(b'function bdOwnerAccess'), combined.index(b"if (defined('BD_LIBRARY_ONLY'))"))

    def test_push_variant_changes_only_the_approved_shop_database(self):
        original = Path(binding.__file__).with_name('runtime_tick.php').read_bytes()
        changed = binding.runner_source()
        self.assertEqual(original.replace(b"'doctor_bike_preview' => 'u227071417_rp_bike'",
                                          b"'doctor_bike_preview' => 'u227071417_rp_drbike_new'"), changed)
        self.assertIn(b"'altamayoz_preview' => 'u227071417_rp_tamayoz'", changed)
        self.assertIn(b'--dry-run', changed)

    def test_legacy_cron_forwarder_requires_an_exact_pinned_private_target(self):
        digest = hashlib.sha256(binding.runner_source()).hexdigest()
        target = binding.PRIVATE+'/shared/retail-runtime-push-'+digest+'.php'
        shim = binding.forwarder(target, digest)
        self.assertIn(digest.encode(), shim)
        self.assertIn(b"PHP_SAPI !== 'cli'", shim)
        for bad in [target+'/../other.php', '/tmp/other.php', target.replace(digest, '0'*64)]:
            with self.assertRaises(ValueError):
                binding.forwarder(bad, digest)

    def test_library_mode_defines_helpers_without_booting_an_app_or_database(self):
        php = 'C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe'
        path = Path(binding.__file__).with_suffix('.php').as_posix()
        code = "define('BD_LIBRARY_ONLY',true);require '"+path+"';echo bdUuid().'\\n'.bdUuid();"
        result = subprocess.run([php, '-r', code], capture_output=True, check=True)
        ids = result.stdout.decode().split('\\n')
        self.assertEqual(2, len(ids))
        self.assertNotEqual(*ids)
        for value in ids:
            self.assertRegex(value, r'^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-a[a-f0-9]{3}-[a-f0-9]{12}$')
        library, _, _ = legacy_snapshot.operator_sources()
        self.assertIn(b"if (defined('LS_LIBRARY_ONLY')) return;", library)

    def test_exif_rotation_and_edge_resize_preserve_aspect_but_reject_wrong_images(self):
        php = 'C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe'
        path = Path(binding.__file__).with_suffix('.php').as_posix()
        code = "define('BD_LIBRARY_ONLY',true);require '"+path+"';echo json_encode([" \
            "bdDimensions([4000,3000],[1600,2133],6),bdDimensions([4000,3000],[4000,3000],1)," \
            "bdDimensions([4000,3000],[1600,2133],1),bdDimensions([4000,3000],[8000,6000],1)," \
            "bdDimensions([4000,3000],[1,1],6)]);"
        result = subprocess.run([php, '-r', code], capture_output=True, check=True)
        self.assertEqual(b'[true,true,false,false,false]', result.stdout)


if __name__ == '__main__':
    unittest.main()
