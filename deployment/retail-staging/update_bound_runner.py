"""Promote a pinned Push/ZIP runner after verifying the current retained cron shim."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import shlex
import subprocess
import sys
import uuid
from bind_drbike import runner_source,forwarder,OLD_RUNNER_HASH
from deploy_files import PRIVATE,write_new
from deploy_runtime import validate_manifest

def main():
 p=argparse.ArgumentParser(description=__doc__)
 p.add_argument('--release',required=True,type=Path)
 p.add_argument('--before-revision',required=True)
 p.add_argument('--before-line-endings',choices=['git','crlf'],default='git')
 p.add_argument('--apply',action='store_true')
 args=p.parse_args()
 if not re.fullmatch('[a-f0-9]{40}',args.before_revision): raise ValueError('explicit_runner_baseline_required')
 root=Path(__file__).resolve().parents[2]
 original=subprocess.check_output(['git','show',args.before_revision+':deployment/retail-staging/runtime_tick.php'],cwd=root)
 if args.before_line_endings=='crlf': original=original.replace(b'\r\n',b'\n').replace(b'\n',b'\r\n')
 old=b"'doctor_bike_preview' => 'u227071417_rp_bike'"
 new=b"'doctor_bike_preview' => 'u227071417_rp_drbike_new'"
 if original.count(old)!=1: raise ValueError('runner_database_baseline_changed')
 before=original.replace(old,new)
 before_hash=hashlib.sha256(before).hexdigest()
 before_shim=forwarder(PRIVATE+'/shared/retail-runtime-push-'+before_hash+'.php',before_hash)
 after=runner_source()
 digest=hashlib.sha256(after).hexdigest()
 target=PRIVATE+'/shared/retail-runtime-push-'+digest+'.php'
 shim=forwarder(target,digest)
 identity=json.load(sys.stdin)
 if identity['username']!='u227071417': raise ValueError('account_scope_changed')
 manifest=json.loads(args.release.read_text(encoding='utf-8'))
 release=validate_manifest(manifest)
 import paramiko
 client=paramiko.SSHClient(); client.load_host_keys(str(Path.home()/'.ssh/known_hosts'));client.set_missing_host_key_policy(paramiko.RejectPolicy())
 try:
  client.connect('147.93.54.40',port=65002,username=identity['username'],password=identity.pop('password'),look_for_keys=False,allow_agent=False,timeout=25)
  entry=PRIVATE+'/shared/retail-runtime-push-'+OLD_RUNNER_HASH+'.php'
  with client.open_sftp() as sftp:
   sftp.get_channel().settimeout(45)
   def read(path):
    if sftp.normalize(path.rsplit('/',1)[0])!=path.rsplit('/',1)[0]: raise ValueError('linked_runtime_scope')
    with sftp.open(path,'rb') as stream: return stream.read()
   if json.loads(read(release+'/staging-release.json'))!=manifest: raise ValueError('release_changed')
   current=read(entry)
   if current not in [before_shim,shim]: raise ValueError('retained_cron_entry_changed')
   if read(PRIVATE+'/shared/retail-runtime-push-'+before_hash+'.php')!=before: raise ValueError('runner_baseline_changed')
   if not args.apply:
    print(json.dumps(dict(preview=True,cron_unchanged=True,runner_sha256=digest,allows=['runtime.push','owned-stock-zip','bound-meta-poll'],database_mutations=False)));return
   try:
    if read(target)!=after: raise ValueError('pinned_runner_changed')
   except FileNotFoundError: write_new(sftp,target,after,0o600)
  incoming,out,err=client.exec_command('/opt/alt/php83/usr/bin/php '+shlex.quote(target)+' --dry-run',timeout=90)
  incoming.close(); raw=out.read();err.read();code=out.channel.recv_exit_status()
  report=json.loads(raw)
  if code or report.get('identity_verified') is not True or report.get('mode')!='dry-run': raise ValueError('runner_preflight_failed')
  # Hold the same flock used by cron while atomically replacing its tiny shim.
  with client.open_sftp() as sftp:
   sftp.get_channel().settimeout(45)
   temporary=entry+'.'+uuid.uuid4().hex
   backup=PRIVATE+'/shared/runtime-entry-before-'+uuid.uuid4().hex+'.php'
   write_new(sftp,backup,current,0o600);write_new(sftp,temporary,shim,0o600)
  script="$p="+json.dumps(entry)+";$t="+json.dumps(temporary)+";$f=fopen("+json.dumps(PRIVATE+'/shared/retail-runtime-push.lock')+",'c');if(!$f||!flock($f,LOCK_EX|LOCK_NB))exit(4);if(is_link($p)||hash_file('sha256',$p)!=="+json.dumps(hashlib.sha256(current).hexdigest())+")exit(5);if(!rename($t,$p))exit(6);"
  incoming,out,err=client.exec_command('/opt/alt/php83/usr/bin/php -r '+shlex.quote(script),timeout=30)
  incoming.close();out.read();err.read();code=out.channel.recv_exit_status()
  if code: raise ValueError({4:'runtime_runner_busy',5:'runtime_entry_changed_before_promotion',6:'runtime_entry_rename_failed'}.get(code,'runtime_entry_not_promoted'))
  with client.open_sftp() as sftp:
   sftp.get_channel().settimeout(45)
   if read(entry)!=shim: raise ValueError('runtime_entry_verification_failed')
  print(json.dumps(dict(applied=True,runner_sha256=digest,cron_unchanged=True,database_mutations=False,backup=backup)))
 finally: client.close()
if __name__=='__main__':
 try: main()
 except Exception as error:
  code=str(error) if isinstance(error,ValueError) and re.fullmatch('[a-z_]{1,90}',str(error)) else 'bounded_runner_update_failed'
  print(json.dumps(dict(error=code,type=type(error).__name__)));sys.exit(3)
