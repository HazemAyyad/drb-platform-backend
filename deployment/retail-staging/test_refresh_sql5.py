import gzip
import json
from pathlib import Path
import subprocess
import tempfile
import unittest


PHP = 'C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe'
ROOT = Path(__file__).parent


class Sql5InplaceGuardTest(unittest.TestCase):
    def invoke(self,body,payload=None):
        script = "define('S5_LIBRARY_ONLY',true);require '"+(ROOT/'refresh_sql5_inplace.php').as_posix()+"';"+body
        result = subprocess.run([PHP,'-r',script],input=json.dumps(payload),text=True,capture_output=True)
        self.assertEqual(0,result.returncode,result.stderr)
        return json.loads(result.stdout)

    def test_sql_splitter_preserves_semicolons_quotes_and_chunk_boundaries(self):
        sql = "INSERT INTO `products` ( `id` , `label` ) VALUES ( 1 , '"+('x'*65520)+";quoted\\\'value' ) ;\nINSERT INTO `products` ( `id` , `label` ) VALUES ( 2 , 'next' ) ;\n"
        with tempfile.TemporaryDirectory(dir='F:/retail-platform-build-cache/test-temp') as folder:
            path = Path(folder)/'fixture.sql.gz'
            with gzip.open(path,'wb') as stream: stream.write(sql.encode())
            data = self.invoke("$p=json_decode(stream_get_contents(STDIN),true);$a=iterator_to_array(s5Statements($p));echo json_encode(['count'=>count($a),'first_ends'=>str_ends_with($a[0],\"value' ) ;\")]);",path.as_posix())
            self.assertEqual(dict(count=2,first_ends=True),data)

    def test_insert_contract_rejects_ddl_protected_tables_and_wrong_columns(self):
        body = "$a=json_decode(stream_get_contents(STDIN),true);try{$t=s5InsertTable($a,['products'=>['columns'=>['id','label']],'users'=>['columns'=>['id']]]);echo json_encode(['table'=>$t]);}catch(Throwable $e){echo json_encode(['error'=>$e->getMessage()]);}"
        self.assertEqual({'table':'products'},self.invoke(body,"INSERT INTO `products` ( `id` , `label` ) VALUES ( 1 , 'sample' ) ;"))
        for sql in ['DROP TABLE `products`;','INSERT INTO `users` ( `id` ) VALUES ( 1 ) ;','INSERT INTO `products` ( `id` ) VALUES ( 1 ) ;']:
            self.assertIn('error',self.invoke(body,sql))

    def test_update_cannot_start_without_frozen_source(self):
        result = subprocess.run([PHP,'-r',"$envelope=['payload'=>['operation'=>'apply-inplace','source_frozen'=>false]];require '"+(ROOT/'refresh_sql5_inplace.php').as_posix()+"';"],text=True,capture_output=True)
        self.assertEqual(3,result.returncode)
        self.assertEqual('explicit_sql5_frozen_refresh_required',json.loads(result.stdout)['error'])


if __name__ == '__main__': unittest.main()
