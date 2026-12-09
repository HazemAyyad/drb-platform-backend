"""Preview SQL6 row conflicts against the current platform copy without writing data."""
import argparse
import base64
import hashlib
import json
from pathlib import Path
import shlex
import stat
import sys
from deploy_runtime import expected_hash, git, validate_manifest
from refresh_sql6_current_audit import SOURCES
from prepare_sql6_delta import SOURCE, PREVIOUS


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--directory',type=Path,required=True)
    parser.add_argument('--previous-directory',type=Path,required=True)
    parser.add_argument('--release',type=Path,required=True)
    parser.add_argument('--output',type=Path,required=True)
    args=parser.parse_args()
    release=json.loads(args.release.read_text(encoding='utf-8')); validate_manifest(release)
    previous=json.loads((args.previous_directory/'source-manifest.json').read_text(encoding='utf-8'))
    plan=json.loads((args.directory/'row-delta-plan.json').read_text(encoding='utf-8'))
    if previous['source_sha256']!=PREVIOUS or plan['source_sha256']!=SOURCE: raise ValueError('pinned_delta_plan_required')
    archive=args.directory/'row-delta.json.gz'
    if archive.is_symlink() or hashlib.file_digest(archive.open('rb'),'sha256').hexdigest()!=plan['gzip_sha256']: raise ValueError('delta_payload_changed')
    sources={name:hashlib.sha256(git('show','HEAD:'+name)).hexdigest() for name in SOURCES}
    if any(expected_hash(release,name)!=digest for name,digest in sources.items()): raise ValueError('delta_deployed_sources_changed')
    identity=json.load(sys.stdin)
    if identity.get('username')!='u227071417': raise ValueError('delta_host_account_changed')
    root=Path(__file__).parent
    envelope=dict(source=base64.b64encode(Path(__file__).with_suffix('.php').read_bytes()[5:]).decode(),
        current_library=base64.b64encode((root/'refresh_sql6_current_audit.php').read_bytes()[5:]).decode(),
        payload=dict(operation='preview-delta',action='preview',release=release,snapshot=previous,sources=sources,plan=plan))
    import paramiko
    client=paramiko.SSHClient();client.load_host_keys(str(Path.home()/'.ssh/known_hosts'));client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40',port=65002,username=identity['username'],password=identity.pop('password'),look_for_keys=False,allow_agent=False,timeout=25)
        directory='/home/u227071417/retail-platform-staging/shared/sql6-delta-'+SOURCE[:24]
        with client.open_sftp() as sftp:
            sftp.get_channel().settimeout(60)
            try: sftp.mkdir(directory,0o700)
            except IOError:
                if not stat.S_ISDIR(sftp.lstat(directory).st_mode): raise ValueError('delta_directory_invalid')
            if sftp.normalize(directory)!=directory: raise ValueError('delta_directory_linked')
            remote=directory+'/row-delta.json.gz'
            try:
                info=sftp.lstat(remote)
                if not stat.S_ISREG(info.st_mode) or info.st_size!=plan['gzip_bytes']: raise ValueError('remote_delta_changed')
            except FileNotFoundError:
                with sftp.open(remote,'wx') as target,archive.open('rb') as source:
                    sftp.chmod(remote,0o600);target.set_pipelined(True)
                    while chunk:=source.read(1024*1024):target.write(chunk)
        code="$envelope=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);eval(base64_decode($envelope['source'],true));"
        stream,output,errors=client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -r '+shlex.quote(code),timeout=600)
        stream.write(json.dumps(envelope));stream.flush();stream.channel.shutdown_write()
        report=json.loads(output.read());errors.read();status=output.channel.recv_exit_status()
        args.output.write_text(json.dumps(report,indent=2),encoding='utf-8')
        print(json.dumps({k:v for k,v in report.items() if k not in ['counts','conflicts','task_metadata','foreign_keys']}|dict(conflict_count=len(report.get('conflicts',[])),conflict_tables=sorted(set(c['table'] for c in report.get('conflicts',[]))))));sys.exit(status)
    finally:client.close()


if __name__=='__main__':
    try:main()
    except Exception as error:
        print(json.dumps(dict(error='sql6_delta_preview_failed',type=type(error).__name__)));sys.exit(3)
