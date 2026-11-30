import gzip
import hashlib
from pathlib import Path
import tempfile
import unittest

from snapshot_sql import prepare, statements, validate_statement


CREATE = 'CREATE TABLE `items` (`id` bigint NOT NULL, `amount` decimal(12,2) DEFAULT NULL, `body` text DEFAULT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'


class SnapshotValidationTest(unittest.TestCase):
    def validate(self, sql):
        tables={}; migrations=[]
        for tokens in statements(sql):
            validate_statement(tokens,tables,migrations)
        return tables,migrations

    def test_literal_text_preserves_semicolons_comments_escapes_and_arabic(self):
        sql=CREATE+r"INSERT INTO `items` (`id`,`amount`,`body`) VALUES (1,'12.35','نص; DROP TABLE users; \' -- text'),(2,-2.10,'/* comment */');"
        tables,_=self.validate(sql)
        self.assertEqual(2,tables['items']['rows'])
        self.assertEqual('10.25',format(tables['items']['_numeric']['amount'],'f'))
        self.assertEqual(3,tables['items']['_numeric']['id'])

    def test_cross_database_selectors_programs_and_account_commands_are_denied(self):
        for sql in ['USE original;', 'DROP TABLE `items`;', 'GRANT SELECT ON *.* TO x;',
                    'CREATE TABLE `original`.`items` (`id` int) ENGINE=InnoDB;',
                    'CREATE EVENT `e` ON SCHEDULE EVERY 1 SECOND DO SELECT 1;',
                    "/*!50000 DROP TABLE users */;", '/*M!100100 SELECT 1 */;']:
            with self.subTest(sql=sql), self.assertRaises(ValueError): self.validate(sql)

    def test_insert_expressions_and_reading_server_files_are_denied(self):
        for row in ["(1,1,SLEEP(3))", "(1,1,LOAD_FILE('/file'))", "(1,1,@secret)",
                    "(1,1,'ok') ON DUPLICATE KEY UPDATE id=2", "(1,1,'x'),"]:
            with self.subTest(row=row),self.assertRaises(ValueError):
                self.validate(CREATE+'INSERT INTO `items` (`id`,`amount`,`body`) VALUES '+row+';')

    def test_inserts_must_match_declared_column_order_and_width(self):
        for tail in ["(`body`,`id`,`amount`) VALUES ('x',1,2)",
                     "(`id`,`amount`,`body`) VALUES (1,2)","(`id`,`amount`,`body`) SELECT 1,2,'x'"]:
            with self.subTest(tail=tail),self.assertRaises((ValueError,IndexError)):
                self.validate(CREATE+'INSERT INTO `items` '+tail+';')

    def test_ddl_functions_files_and_external_foreign_keys_are_denied(self):
        for ddl in [CREATE.replace('DEFAULT NULL','DEFAULT SLEEP(1)',1),
                    CREATE.replace('DEFAULT NULL',"DEFAULT (LOAD_FILE('/x'))",1),
                    CREATE.replace('ENGINE=InnoDB',"ENGINE=InnoDB DATA DIRECTORY='/tmp'"),
                    CREATE+'ALTER TABLE `items` ADD CONSTRAINT `f` FOREIGN KEY (`id`) REFERENCES `original`.`users` (`id`);']:
            with self.subTest(ddl=ddl),self.assertRaises(ValueError): self.validate(ddl)

    def test_only_expected_dump_session_settings_are_accepted(self):
        self.validate('SET SQL_MODE="NO_AUTO_VALUE_ON_ZERO"; SET time_zone="+00:00"; START TRANSACTION; COMMIT;')
        for sql in ["SET GLOBAL general_log=1;", "SET SQL_MODE='ANSI_QUOTES';",'SET @a=1;']:
            with self.subTest(sql=sql),self.assertRaises(ValueError): self.validate(sql)

    def test_index_and_foreign_key_receipts_come_from_declared_table_ddl(self):
        tables,_=self.validate(CREATE+
            'ALTER TABLE `items` ADD PRIMARY KEY (`id`), ADD UNIQUE KEY `unique_amount` (`amount`), ADD KEY `body_prefix` (`body`(100));'+
            'ALTER TABLE `items` ADD CONSTRAINT `self_parent` FOREIGN KEY (`id`) REFERENCES `items` (`id`);')
        self.assertEqual(['PRIMARY','unique_amount','body_prefix'],tables['items']['index_names'])
        self.assertEqual(['self_parent'],tables['items']['foreign_key_names'])

    def test_mariadb_json_checks_are_accepted_without_admitting_executable_defaults(self):
        self.validate('CREATE TABLE `documents` (`payload` longtext CHECK (json_valid(`payload`))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;')
        with self.assertRaises(ValueError):
            self.validate(CREATE.replace('DEFAULT NULL','DEFAULT `run_code`()',1))

    def test_archive_is_deterministic_and_contains_only_validated_table_sql(self):
        sql=("-- source metadata\n/*!40101 SET NAMES utf8mb4 */;\n"+CREATE+
             "INSERT INTO `items` (`id`,`amount`,`body`) VALUES (1,'12.35','x');").encode()
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/test-temp') as directory:
            root=Path(directory); source=root/'source.sql'; source.write_bytes(sql)
            digest=hashlib.sha256(sql).hexdigest()
            first=prepare(source,root/'a.gz',digest)
            second=prepare(source,root/'b.gz',digest)
            self.assertEqual(first,second)
            canonical=gzip.decompress((root/'a.gz').read_bytes())
            self.assertNotIn(b'source metadata',canonical)
            self.assertIn(b"SET time_zone='+00:00'",canonical)
            self.assertEqual(hashlib.sha256(canonical).hexdigest(),first['canonical_sha256'])
            self.assertEqual('12.35',first['tables']['items']['numeric_sums']['amount'])

    def test_changed_source_and_existing_artifact_are_preserved(self):
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/test-temp') as directory:
            root=Path(directory); source=root/'source.sql'; source.write_text(CREATE)
            artifact=root/'exists.gz'; artifact.write_bytes(b'preserve')
            with self.assertRaises(ValueError): prepare(source,artifact,'0'*64)
            self.assertEqual(b'preserve',artifact.read_bytes())
            with self.assertRaises(ValueError): prepare(source,root/'new.gz','0'*64)
            self.assertFalse((root/'new.gz').exists())

    def test_invalid_sql_never_leaves_a_partial_import_artifact(self):
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/test-temp') as directory:
            root=Path(directory); source=root/'source.sql'; source.write_bytes((CREATE+'DROP DATABASE original;').encode())
            with self.assertRaises(ValueError): prepare(source,root/'new.gz',hashlib.sha256(source.read_bytes()).hexdigest())
            self.assertFalse((root/'new.gz').exists())


if __name__=='__main__': unittest.main()
