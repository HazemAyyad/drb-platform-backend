"""Run only the two reviewed additive runtime migrations on claimed platform DBs."""
import argparse
import hashlib
import json
from pathlib import Path
import shlex
import sys
from deploy_files import PRIVATE,write_new
from deploy_runtime import git,expected_hash,validate_manifest

def main():
 p=argparse.ArgumentParser(description=__doc__);p.add_argument('--release',required=True,type=Path);p.add_argument('--apply',action='store_true');args=p.parse_args()
 manifest=json.loads(args.release.read_text(encoding='utf-8'));validate_manifest(manifest)
 sources={}
 for path in ['database/platform-migrations/2026_12_02_000002_create_platform_provider_calls.php','database/migrations/2026_12_02_000001_create_platform_mail_outbox_table.php']:
  digest=hashlib.sha256(git('show','HEAD:'+path)).hexdigest()
  if expected_hash(manifest,path)!=digest: raise ValueError('deploy_reviewed_runtime_schema_first')
  sources[path]=digest
 source=Path(__file__).with_suffix('.php').read_bytes();target=PRIVATE+'/shared/runtime-schema-'+hashlib.sha256(source).hexdigest()+'.php'
 identity=json.load(sys.stdin)
 if identity['username']!='u227071417':raise ValueError('account_scope_changed')
 import paramiko
 client=paramiko.SSHClient();client.load_host_keys(str(Path.home()/'.ssh/known_hosts'));client.set_missing_host_key_policy(paramiko.RejectPolicy())
 try:
  client.connect('147.93.54.40',port=65002,username=identity['username'],password=identity.pop('password'),look_for_keys=False,allow_agent=False,timeout=25)
  with client.open_sftp() as sftp:
   sftp.get_channel().settimeout(45)
   if sftp.normalize(PRIVATE+'/shared')!=PRIVATE+'/shared':raise ValueError('private_root_changed')
   try:
    with sftp.open(target,'rb') as stream:
     if stream.read()!=source:raise ValueError('pinned_schema_operator_changed')
   except FileNotFoundError:write_new(sftp,target,source,0o600)
  incoming,out,err=client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 '+shlex.quote(target),timeout=120)
  incoming.write(json.dumps(dict(action='apply' if args.apply else 'preview',release=manifest,sources=sources)));incoming.flush();incoming.channel.shutdown_write()
  raw=out.read();err.read();code=out.channel.recv_exit_status();report=json.loads(raw);print(json.dumps(report));sys.exit(code)
 finally:client.close()
if __name__=='__main__':
 try:main()
 except Exception as error:print(json.dumps(dict(error='runtime_schema_operator_failed',type=type(error).__name__)));sys.exit(3)
