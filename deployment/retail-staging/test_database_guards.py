import importlib.util
import json
import os
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location('check_databases', ROOT/'check_databases.py')
checker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(checker)


class NewDatabaseGuards(unittest.TestCase):
    def profiles(self):
        return {'domain': 'retail-platform.dr-bike.shop', **{
            role: {'database': name, 'username': name, 'host': 'localhost',
                   'port': 3306, 'password': 'fake-test-password'}
            for role, name in checker.EXPECTED.items()}}

    def test_rejects_scope_changes_before_any_connection(self):
        checker.validate_profiles(self.profiles())
        for key, value in [('database', 'doctor_bike'), ('username', 'root'),
                           ('host', 'localhost;dbname=doctor_bike'), ('port', 3307),
                           ('password', ''), ('password', 'value\nINJECT=1')]:
            profiles = self.profiles()
            profiles['central'][key] = value
            with self.subTest(key=key, value=value), self.assertRaises(ValueError):
                checker.validate_profiles(profiles)
        profiles = self.profiles()
        profiles['domain'] = 'dr-bike.shop'
        with self.assertRaises(ValueError):
            checker.validate_profiles(profiles)

    def test_dotenv_secret_quoting_preserves_special_characters_without_framework_boot(self):
        php = os.environ.get('RETAIL_PHP_BINARY')
        if not php:
            self.skipTest('Set RETAIL_PHP_BINARY')
        samples = ['single\'quote', 'double"quote', '${APP_KEY}', 'back\\slash',
                   'space # hash', 'true', '(null)', 'arabic-تجربة', '\'"\\${DB_PASSWORD}#']
        command = ('define("STAGING_GUARDS_ONLY",true); require '
                   +json.dumps((ROOT/'bootstrap_databases.php').as_posix())+'; require '
                   +json.dumps((ROOT.parents[1]/'vendor/autoload.php').as_posix())+'; '
                   +'$samples=json_decode(stream_get_contents(STDIN),true); '
                   +'foreach($samples as $value){$parsed=Dotenv\\Dotenv::parse("SECRET=".stagingEnvQuote($value)); '
                   +'if($parsed["SECRET"]!==$value){exit(2);}} '
                   +'foreach(["a\\nb","a\\rb","a\\0b"] as $value){try{stagingEnvQuote($value);exit(3);}catch(RuntimeException $e){}} '
                   +'echo "quoting_verified";')
        result = subprocess.run([php, '-r', command], input=json.dumps(samples),
                                text=True, capture_output=True, check=True)
        self.assertEqual('quoting_verified', result.stdout)
        self.assertEqual('', result.stderr)

    def test_php_preflight_rejects_foreign_domain_without_connecting(self):
        php = os.environ.get('RETAIL_PHP_BINARY')
        if not php:
            self.skipTest('Set RETAIL_PHP_BINARY')
        result = subprocess.run([php, str(ROOT/'database_preflight.php')],
                                input='{"domain":"dr-bike.shop"}',
                                text=True, capture_output=True)
        self.assertEqual(3, result.returncode)
        self.assertEqual('preflight_scope_or_input_rejected', json.loads(result.stdout)['error'])
        self.assertEqual('', result.stderr)

    def test_actual_phase8_mysql_create_sql_has_valid_identifier_lengths_without_pdo(self):
        php = os.environ.get('RETAIL_PHP_BINARY')
        if not php:
            self.skipTest('Set RETAIL_PHP_BINARY')
        result = subprocess.run([php, str(ROOT/'check_migration_sql.php')],
                                text=True, capture_output=True, check=True)
        report = json.loads(result.stdout)
        self.assertGreaterEqual(report['compiled_migrations'], 12)
        self.assertFalse(report['database_connected'])
        self.assertEqual([], report['invalid_identifiers'])


if __name__ == '__main__':
    unittest.main()
