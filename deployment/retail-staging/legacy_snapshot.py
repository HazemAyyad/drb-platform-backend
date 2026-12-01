"""Operate only the user's separately supplied, quarantined DRB snapshot database.

SSH/database credentials arrive on stdin. No credential arguments or report values.
"""
import argparse
import hashlib
import json
from pathlib import Path
import shlex
import sys
import stat
import time
import re
import uuid

from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new
from deploy_runtime import git, validate_manifest, expected_hash

DATABASE = 'u227071417_rp_drbike_new'
LOCAL_RECOVERY = Path('F:/retail-platform-build-cache/tenant-backups/drbike-new-precutover-20261130.rtb')
LOCAL_FULL_MEDIA = Path('F:/retail-platform-build-cache/tenant-backups/drbike-new-full-media-20261130.rtb')


def file_hash(path):
    with path.open('rb') as stream:
        return hashlib.file_digest(stream,'sha256').hexdigest()


def operator_sources():
    helper=Path(__file__).with_name('snapshot_recovery.php').read_bytes()
    digest=hashlib.sha256(helper).hexdigest()
    source=Path(__file__).with_suffix('.php').read_bytes()
    if source.count(b'__RECOVERY_HASH__')!=1:
        raise ValueError('pinned_recovery_helper_required')
    media=Path(__file__).with_name('snapshot_media.php').read_bytes()
    if not media.startswith(b'<?php') or source.count(b'// __MEDIA_FUNCTIONS__')!=1:
        raise ValueError('pinned_media_helper_required')
    source=source.replace(b'// __MEDIA_FUNCTIONS__',b'// media-helper-sha256:'+hashlib.sha256(media).hexdigest().encode()+b'\n'+media[5:])
    return source.replace(b'__RECOVERY_HASH__',digest.encode()),helper,digest


def media_sources(release):
    result={}
    for path in ['app/Services/Platform/ImportedMedia.php','app/Services/Platform/EmployeePrivateMedia.php',
                 'app/Services/Platform/SafeImportedSvg.php','app/Services/Storefront/PublicStoreProduct.php',
                 'app/Http/Controllers/Platform/PublicStoreController.php']:
        digest=hashlib.sha256(git('show','HEAD:'+path)).hexdigest()
        if expected_hash(release,path)!=digest:
            raise ValueError('deploy_exact_media_contract_first')
        result[path]=digest
    return result


def recovery_sources(release):
    result={}
    for path in ['app/Tenancy/Operations/MysqlSnapshot.php','app/Tenancy/Operations/BackupCipher.php',
                 'app/Tenancy/Operations/StreamingBackupArchive.php']:
        digest=hashlib.sha256(git('show','HEAD:'+path)).hexdigest()
        if expected_hash(release,path)!=digest:
            raise ValueError('deploy_exact_recovery_source_first')
        result[path]=digest
    return result


def download_recovery(sftp,report,ssh,full_media=False):
    valid=report.get('streamed_inputs_verified') is True if full_media else report.get('archive_authenticated') and report.get('all_entry_hashes_verified')
    if report.get('database')!=DATABASE or not valid \
            or type(report.get('artifact_bytes')) is not int or not 0<report['artifact_bytes']<=10*1024**3:
        raise ValueError('verified_quarantine_backup_required')
    target=LOCAL_FULL_MEDIA if full_media else LOCAL_RECOVERY
    if target.is_symlink() or not target.parent.is_dir() or target.parent.resolve()!=target.parent \
            or not target.resolve().is_relative_to(Path('F:/retail-platform-build-cache/tenant-backups').resolve()):
        raise ValueError('private_recovery_copy_required')
    if not target.exists():
        remote=PRIVATE+'/shared/legacy-drbike-20261130/'+('full-media-backup.rtb' if full_media else 'precutover-backup.rtb')
        info=sftp.lstat(remote)
        if not stat.S_ISREG(info.st_mode) or info.st_size!=report['artifact_bytes'] \
                or sftp.normalize(remote.rsplit('/',1)[0])!=remote.rsplit('/',1)[0]:
            raise ValueError('private_recovery_artifact_required')
        temporary=target.with_suffix('.partial-'+uuid.uuid4().hex)
        print(json.dumps({'stage':'copying_encrypted_backup','bytes':report['artifact_bytes']}),flush=True)
        if full_media:
            ssh.get_transport().default_window_size=64*1024*1024
        incoming,output,errors=ssh.exec_command('/bin/cat '+shlex.quote(remote),timeout=60)
        incoming.close()
        size=0;digest=hashlib.sha256();last_progress=time.monotonic()
        with temporary.open('xb') as outgoing:
            while chunk:=output.read(1024*1024):
                size+=len(chunk)
                if size>report['artifact_bytes']:
                    raise ValueError('recovery_download_size_changed')
                outgoing.write(chunk);digest.update(chunk)
                if full_media and time.monotonic()-last_progress>=45:
                    print(json.dumps({'stage':'copying_encrypted_backup','received_bytes':size,'total_bytes':report['artifact_bytes']}),flush=True)
                    last_progress=time.monotonic()
        if output.channel.recv_exit_status()!=0 or size!=report['artifact_bytes'] or digest.hexdigest()!=report['artifact_sha256']:
            raise ValueError('recovery_download_checksum_changed')
        temporary.rename(target)
    if target.stat().st_size!=report['artifact_bytes'] or file_hash(target)!=report['artifact_sha256']:
        raise ValueError('existing_recovery_copy_changed')
    report.update(local_encrypted_copy=str(target),local_copy_verified=True)


def schema_payload(snapshot, release):
    validate_manifest(release)
    paths=git('ls-tree','-r','--name-only','HEAD','database/migrations').decode().splitlines()
    pending=sorted(path for path in paths if Path(path).stem not in snapshot['migrations'])
    if len(pending)!=21:
        raise ValueError('review_exact_additional_migrations')
    result={}
    for path in pending:
        digest=hashlib.sha256(git('show','HEAD:'+path)).hexdigest()
        if expected_hash(release,path)!=digest:
            raise ValueError('deploy_exact_additional_migration_first')
        result[Path(path).stem]=digest
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['preflight','import','verify','inspect','finalize','schema-plan','schema-apply','schema-verify','readiness','copy-employee-media','identity-plan','asset-audit','copy-other-assets','media-plan','media-prepare','discard-generated-full-backup','recovery-backup','recovery-restore','recovery-media-backup'])
    parser.add_argument('--output', required=True, type=Path)
    parser.add_argument('--snapshot', type=Path)
    parser.add_argument('--archive', type=Path)
    parser.add_argument('--release', type=Path)
    parser.add_argument('--account-free-bytes',type=int,help='Current account quota free space from hPanel, never filesystem df')
    parser.add_argument('--streamed-offsite',action='store_true',help='Reserve one streamed encrypted archive; verify the complete archive on F')
    parser.add_argument('--download-full-media',action='store_true',help='Download and deeply verify the complete encrypted media backup on F')
    parser.add_argument('--media-plan-sha256',help='Exact reviewed private media plan digest for preparation')
    args = parser.parse_args()
    payload=dict(action=args.action)
    if args.action=='media-prepare':
        if not args.media_plan_sha256 or re.fullmatch('[a-f0-9]{64}',args.media_plan_sha256) is None:
            raise ValueError('reviewed_media_plan_digest_required')
        payload['media_plan_sha256']=args.media_plan_sha256
    if args.download_full_media and args.action!='recovery-media-backup':
        raise ValueError('full_media_download_scope_required')
    if args.account_free_bytes is not None:
        if args.account_free_bytes<0: raise ValueError('invalid_account_quota')
        payload['account_free_bytes']=args.account_free_bytes
    if args.action!='preflight':
        if not args.snapshot:
            raise ValueError('validated_manifest_required')
        payload['snapshot']=json.loads(args.snapshot.read_text(encoding='utf-8'))
        if payload['snapshot'].get('source_sha256')!='2b0efafe9de55384a7fbf0d1e01160b9ad77a406fe285197f973297b27aa48b3':
            raise ValueError('pinned_snapshot_required')
    if args.action=='import':
        if not args.archive or args.archive.is_symlink() or not args.archive.is_file() \
                or args.archive.stat().st_size!=payload['snapshot']['gzip_bytes'] \
                or hashlib.sha256(args.archive.read_bytes()).hexdigest()!=payload['snapshot']['gzip_sha256']:
            raise ValueError('validated_archive_required')
    if args.streamed_offsite:
        if args.action not in ['readiness','copy-employee-media']:
            raise ValueError('streamed_media_copy_scope_required')
        proof=json.loads(Path('F:/retail-platform-build-cache/phase9-logs/drbike-new-offsite-verified-20261130.json').read_text(encoding='utf-8'))
        if proof.get('artifact_sha256')!='80a2df7d5fe9226f4e1c610950a612f5c647eae1a452e56184dfaa776666095b' \
                or proof.get('all_entry_hashes_verified') is not True or proof.get('database_connection_opened') is not False:
            raise ValueError('successful_file_only_offsite_verification_required')
        payload.update(backup_storage_mode='streamed-offsite',offsite_proof=proof)
    if args.action.startswith(('schema-','recovery-','media-')) or args.action=='identity-plan' or args.streamed_offsite:
        if not args.release:
            raise ValueError('claimed_release_required')
        payload['release']=json.loads(args.release.read_text(encoding='utf-8'))
        if args.action.startswith('schema-'):
            payload['migrations']=schema_payload(payload['snapshot'],payload['release'])
        else:
            validate_manifest(payload['release'])
    if args.action.startswith('recovery-'):
        import private_backup_key
        payload['backup_key_sha256']=private_backup_key.validate(private_backup_key.load())
        payload['backup_id']=str(uuid.uuid4())
        payload['recovery_sources']=recovery_sources(payload['release'])
        if args.action=='recovery-restore':
            if not LOCAL_RECOVERY.is_file() or LOCAL_RECOVERY.is_symlink():
                raise ValueError('offsite_encrypted_copy_required')
            payload['offsite_sha256']=file_hash(LOCAL_RECOVERY)
    elif args.streamed_offsite:
        payload['recovery_sources']=recovery_sources(payload['release'])
    if args.action.startswith('media-'):
        payload['media_sources']=media_sources(payload['release'])
    private = json.load(sys.stdin)
    if private.get('username') != 'u227071417' or private.get('database', {}).get('name') != DATABASE \
            or private['database'].get('username') != DATABASE:
        raise ValueError('named_quarantine_required')
    source,helper,helper_digest = operator_sources()
    target = PRIVATE+'/shared/legacy-snapshot-'+hashlib.sha256(source).hexdigest()+'.php'
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=private['username'],
                       password=private.pop('password'), look_for_keys=False, allow_agent=False,
                       timeout=25, banner_timeout=45, auth_timeout=30)
        with client.open_sftp() as sftp:
            if sftp.normalize(PRIVATE+'/shared') != PRIVATE+'/shared':
                raise ValueError('private_root_required')
            with sftp.open(PRIVATE+'/scope.json', 'rb') as stream:
                if json.load(stream) != dict(schema=1, domain=DOMAIN, public_root=PUBLIC):
                    raise ValueError('scope_mismatch')
            helper_target=PRIVATE+'/shared/snapshot-recovery-'+helper_digest+'.php'
            try:
                with sftp.open(helper_target,'rb') as stream:
                    if stream.read()!=helper: raise ValueError('recovery_helper_source_changed')
            except FileNotFoundError:
                write_new(sftp,helper_target,helper,0o600)
            try:
                with sftp.open(target, 'rb') as stream:
                    if stream.read() != source:
                        raise ValueError('operator_source_changed')
            except FileNotFoundError:
                write_new(sftp, target, source, 0o600)
            if args.action!='preflight':
                directory=PRIVATE+'/shared/legacy-drbike-20261130'
                try:
                    info=sftp.lstat(directory)
                    if not stat.S_ISDIR(info.st_mode) or sftp.normalize(directory)!=directory:
                        raise ValueError('private_snapshot_directory_required')
                except FileNotFoundError:
                    if args.action!='import': raise
                    sftp.mkdir(directory,0o700)
                if args.action=='import':
                    remote=directory+'/validated.sql.gz'
                    try:
                        info=sftp.lstat(remote)
                        if not stat.S_ISREG(info.st_mode) or info.st_size!=payload['snapshot']['gzip_bytes']:
                            raise ValueError('existing_private_archive_changed')
                        digest=hashlib.sha256()
                        with sftp.open(remote,'rb') as stream:
                            while chunk:=stream.read(1024*1024): digest.update(chunk)
                        if digest.hexdigest()!=payload['snapshot']['gzip_sha256']:
                            raise ValueError('existing_private_archive_changed')
                    except FileNotFoundError:
                        # Exclusive mode, private umask/chmod before writing row data.
                        with sftp.open(remote,'wx') as outgoing, args.archive.open('rb') as incoming:
                            sftp.chmod(remote,0o600)
                            while chunk:=incoming.read(1024*1024): outgoing.write(chunk)
        incoming, output, _ = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -d log_errors=0 '
                                                +shlex.quote(target), timeout=1800)
        payload['database']=private.pop('database')
        incoming.write(json.dumps(payload))
        incoming.flush(); incoming.channel.shutdown_write()
        report = json.loads(output.read()); code = output.channel.recv_exit_status()
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8')
        if code==0 and args.action=='recovery-backup':
            with client.open_sftp() as sftp:
                download_recovery(sftp,report,client)
        if code==0 and args.action=='recovery-media-backup' and args.download_full_media:
            with client.open_sftp() as sftp:
                download_recovery(sftp,report,client,full_media=True)
            import verify_offsite_backup
            verified=verify_offsite_backup.verify(LOCAL_FULL_MEDIA,report)
            if verified['file_count']!=report['file_count'] or verified['table_count']!=report['table_count']:
                raise ValueError('full_media_offsite_scope_changed')
            report.update(verified,offsite_verification_required=False)
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8')
        print(json.dumps({k:v for k,v in report.items() if k!='table_counts'}))
        return code
    finally:
        client.close()


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Exception as error:
        print(json.dumps(dict(error='legacy_snapshot_operator_failed', type=type(error).__name__)))
        sys.exit(3)
