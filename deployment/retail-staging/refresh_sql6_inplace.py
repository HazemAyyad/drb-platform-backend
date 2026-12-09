"""Apply the pinned SQL6 core payload transactionally to the same platform database."""
import argparse
import base64
import hashlib
import json
import gzip
from pathlib import Path
import re
import shlex
import stat
import sys
from deploy_runtime import expected_hash, git, validate_manifest
from refresh_sql6_current_audit import SOURCES
from prepare_sql6_inplace import SOURCE, PREVIOUS


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action',choices=['preview','apply','verify'])
    parser.add_argument('--directory',type=Path,required=True)
    parser.add_argument('--release',type=Path,required=True)
    parser.add_argument('--previous-manifest',type=Path,required=True)
    parser.add_argument('--backup-report',type=Path,required=True)
    parser.add_argument('--output',type=Path,required=True)
    parser.add_argument('--source-frozen',action='store_true')
    parser.add_argument('--platform-unmodified',action='store_true',help='Operator confirmation that business work occurred only in the original app.')
    parser.add_argument('--review')
    args = parser.parse_args()
    if not args.source_frozen or args.action == 'apply' and (not args.platform_unmodified or not re.fullmatch('[a-f0-9]{64}',args.review or '')):
        raise ValueError('sql6_freeze_and_review_required')
    release = json.loads(args.release.read_text(encoding='utf-8')); validate_manifest(release)
    previous = json.loads(args.previous_manifest.read_text(encoding='utf-8'))
    incoming = json.loads((args.directory/'source-manifest.json').read_text(encoding='utf-8'))
    plan = json.loads((args.directory/'core-data-safe-plan.json').read_text(encoding='utf-8'))
    if previous.get('source_sha256') != PREVIOUS or incoming.get('source_sha256') != SOURCE or plan.get('source_sha256') != SOURCE or plan.get('previous_sha256') != PREVIOUS:
        raise ValueError('sql6_pinned_data_required')
    archive = args.directory/'core-data-safe.sql.gz'
    if archive.is_symlink() or hashlib.file_digest(archive.open('rb'),'sha256').hexdigest() != plan['gzip_sha256']:
        raise ValueError('sql6_data_archive_changed')
    backup = json.loads(args.backup_report.read_text(encoding='utf-8'))
    if backup.get('database') != 'u227071417_rp_drbike_next' or backup.get('decompression_verified') is not True:
        raise ValueError('sql6_current_backup_required')
    sources = {name:hashlib.sha256(git('show','HEAD:'+name)).hexdigest() for name in SOURCES}
    if any(expected_hash(release,name) != value for name,value in sources.items()): raise ValueError('sql6_deployed_sources_changed')
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417': raise ValueError('sql6_host_account_changed')
    root = Path(__file__).parent
    delta_plan=json.loads((args.directory/'row-delta-plan.json').read_text(encoding='utf-8'))
    delta_raw=gzip.decompress((args.directory/'row-delta.json.gz').read_bytes())
    if hashlib.sha256(delta_raw).hexdigest()!=delta_plan['payload_sha256']: raise ValueError('sql6_user_delta_changed')
    delta=json.loads(delta_raw)
    if delta['source_sha256']!=SOURCE or delta['previous_sha256']!=PREVIOUS: raise ValueError('sql6_user_source_changed')
    envelope = {key:base64.b64encode((root/name).read_bytes()[5:]).decode() for key,name in dict(
        source='refresh_sql6_inplace.php',current_library='refresh_sql6_current_audit.php',media_library='refresh_media_delta.php',quarantine_library='refresh_quarantine.php',
        delta_library='refresh_sql6_delta.php',user_library='refresh_sql6_users.php').items()}
    envelope['payload'] = dict(action='preview',operation=args.action+'-inplace',source_frozen=args.source_frozen,platform_unmodified=args.platform_unmodified,review=args.review,
        release=release,snapshot=previous,sources=sources,data_plan=plan,incoming_manifest=incoming,backup_directory=backup['backup_directory'],
        user_operations=[op for op in delta['operations'] if op['table']=='users'])
    import paramiko
    client = paramiko.SSHClient(); client.load_host_keys(str(Path.home()/'.ssh/known_hosts')); client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40',port=65002,username=identity['username'],password=identity.pop('password'),look_for_keys=False,allow_agent=False,timeout=25)
        directory = '/home/u227071417/retail-platform-staging/shared/sql6-inplace-v2-'+SOURCE[:24]
        with client.open_sftp() as sftp:
            sftp.get_channel().settimeout(60)
            try: sftp.mkdir(directory,0o700)
            except IOError:
                if not stat.S_ISDIR(sftp.lstat(directory).st_mode): raise ValueError('sql6_private_directory_invalid')
            if sftp.normalize(directory) != directory: raise ValueError('sql6_private_directory_linked')
            remote = directory+'/core-data-safe.sql.gz'
            try:
                info = sftp.lstat(remote)
                if not stat.S_ISREG(info.st_mode) or info.st_size != plan['gzip_bytes']: raise ValueError('sql6_remote_payload_changed')
            except FileNotFoundError:
                with sftp.open(remote,'wx') as target, archive.open('rb') as source:
                    sftp.chmod(remote,0o600); target.set_pipelined(True)
                    while chunk := source.read(1024*1024): target.write(chunk)
        code = "$envelope=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);eval(base64_decode($envelope['source'],true));"
        stream,output,errors = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -r '+shlex.quote(code),timeout=600)
        stream.write(json.dumps(envelope)); stream.flush(); stream.channel.shutdown_write()
        report = json.loads(output.read()); errors.read(); status = output.channel.recv_exit_status()
        args.output.write_text(json.dumps(report,indent=2),encoding='utf-8')
        print(json.dumps({key:value for key,value in report.items() if key not in ['table_counts','protected_tables']})); sys.exit(status)
    finally:
        client.close()


if __name__ == '__main__':
    try: main()
    except Exception as error:
        print(json.dumps(dict(error='sql6_inplace_failed',type=type(error).__name__))); sys.exit(3)
