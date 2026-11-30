"""Claim-guarded employee schema preflight/apply in the two synthetic staging databases only."""
import argparse
import hashlib
import json
from pathlib import Path
import shlex
import stat
import sys
import uuid
from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new
from deploy_runtime import EMPLOYEE_MIGRATIONS, git, validate_manifest, expected_hash

BACKUP_SOURCES = ['app/Tenancy/Operations/'+name+'.php' for name in
                  ['TenantBackup','TenantOperations','MysqlSnapshot','BackupCipher','StreamingBackupArchive','TenantDatabaseAllocator','TenantFiles','StoreOperationLock','TenantExecution']]+['config/tenant_operations.php']
BACKUP_STORES = {'doctor_bike_preview':'11111111-1111-4111-8111-111111111111',
                 'altamayoz_preview':'33333333-3333-4333-8333-333333333333'}


def backup_payload(manifest):
    result = {}
    for path in BACKUP_SOURCES:
        digest = hashlib.sha256(git('show', 'HEAD:'+path)).hexdigest()
        if expected_hash(manifest, path) != digest:
            raise ValueError('deploy_exact_backup_source_first')
        result[path] = digest
    return result


def protect_private_response(report, action, code):
    secret = report.pop('_backup_key', None)
    if secret is not None:
        if action != 'configure-backup' or code:
            raise ValueError('unexpected_private_key_response')
        import private_backup_key as private_keys
        report['backup_key_local_file'] = str(private_keys.KEY_FILE)
        report['backup_key_local_sha256'] = private_keys.protect(secret)
    return report


def download_backups(sftp, report, release, output_root=Path('F:/retail-platform-build-cache/tenant-backups')):
    if set(report.get('runs',{})) != set(BACKUP_STORES):
        raise ValueError('backup_download_store_scope')
    resolved_root=output_root.resolve()
    if resolved_root.drive.upper() != 'F:' or not resolved_root.is_relative_to(Path('F:/retail-platform-build-cache').resolve()) or output_root.is_symlink():
        raise ValueError('private_backup_download_root_required')
    output_root.mkdir(parents=True,exist_ok=True)
    for role,store in BACKUP_STORES.items():
        run=report['runs'][role]
        identifier=str(uuid.UUID(run['id']))
        if identifier!=run['id'] or run['status']!='succeeded' or not run['verification']['archive_verified']:
            raise ValueError('verified_backup_run_required')
        if type(run['artifact_bytes']) is not int or not 0<run['artifact_bytes']<=11*1024*1024*1024:
            raise ValueError('backup_download_size_limit')
        target=output_root/(identifier+'.rtb')
        if not target.resolve().is_relative_to(resolved_root) or target.is_symlink():
            raise ValueError('private_backup_download_scope')
        if target.exists():
            if target.stat().st_size != run['artifact_bytes'] or hashlib.sha256(target.read_bytes()).hexdigest()!=run['artifact_sha256']:
                raise ValueError('existing_backup_copy_mismatch')
        else:
            remote=release+'/storage/app/tenant-backups/'+store+'/'+identifier+'.rtb'
            if sftp.normalize(remote.rsplit('/',1)[0])!=remote.rsplit('/',1)[0] or not stat.S_ISREG(sftp.lstat(remote).st_mode):
                raise ValueError('private_remote_backup_scope')
            temporary=output_root/(identifier+'.partial-'+uuid.uuid4().hex)
            digest=hashlib.sha256(); size=0
            with sftp.open(remote,'rb') as incoming, temporary.open('xb') as outgoing:
                while chunk:=incoming.read(1024*1024):
                    size+=len(chunk)
                    if size>run['artifact_bytes']: raise ValueError('remote_backup_size_changed')
                    digest.update(chunk); outgoing.write(chunk)
            if size!=run['artifact_bytes'] or digest.hexdigest()!=run['artifact_sha256']:
                raise ValueError('downloaded_backup_checksum_mismatch')
            temporary.rename(target)
        run['local_encrypted_copy']=str(target)
        run['local_copy_verified']=True
    return report


def migration_payload(manifest):
    result = {}
    recorded = {}
    for patch in manifest.get('runtime_patches', []):
        recorded.update(patch.get('files', {}))
    for name in EMPLOYEE_MIGRATIONS:
        path = 'database/migrations/'+name+'.php'
        data = git('show', 'HEAD:'+path)
        digest = hashlib.sha256(data).hexdigest()
        if recorded.get(path) != digest:
            raise ValueError('stage_exact_schema_source_first')
        result[name] = digest
    return result


def notification_payload(manifest):
    names=[p for p in git('diff','--name-only','d673efa^','d673efa').decode().splitlines() if p.startswith('app/') and p.endswith('.php')]
    if len(names)!=24:
        raise ValueError('review_notification_source_set')
    result={}
    for path in names:
        digest=hashlib.sha256(git('show','HEAD:'+path)).hexdigest()
        if expected_hash(manifest,path)!=digest:
            raise ValueError('deploy_notification_sources_first')
        result[path]=digest
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['preflight', 'migrate', 'backup-preflight', 'configure-backup', 'backup', 'notification-preflight'])
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--key', help='Stable backup idempotency key, never a secret')
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    validate_manifest(manifest)
    payload = dict(action=args.action, release=manifest, migrations=migration_payload(manifest))
    if args.action=='notification-preflight':
        payload['notification_sources']=notification_payload(manifest)
    if args.action in ['configure-backup','backup']:
        payload['backup_sources'] = backup_payload(manifest)
    if args.action == 'backup':
        import private_backup_key as private_keys
        payload['backup_key_sha256'] = private_keys.validate(private_keys.load())
        if not args.key:
            raise ValueError('stable_backup_request_key_required')
        payload['request_key'] = args.key
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417':
        raise ValueError('unexpected_host_account')
    source = Path(__file__).with_suffix('.php').read_bytes()
    target = PRIVATE+'/shared/employee-schema-'+hashlib.sha256(source).hexdigest()+'.php'
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'], password=identity.pop('password'),
                       look_for_keys=False, allow_agent=False, timeout=25, banner_timeout=45, auth_timeout=30)
        with client.open_sftp() as sftp:
            if sftp.normalize(PRIVATE+'/shared') != PRIVATE+'/shared':
                raise ValueError('linked_operator_directory')
            with sftp.open(PRIVATE+'/scope.json','rb') as stream:
                if json.load(stream) != dict(schema=1,domain=DOMAIN,public_root=PUBLIC):
                    raise ValueError('scope_mismatch')
            try:
                with sftp.open(target,'rb') as stream:
                    if stream.read() != source: raise ValueError('operator_source_changed')
            except FileNotFoundError:
                write_new(sftp,target,source,0o600)
        incoming,output,_ = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -d log_errors=0 '+shlex.quote(target),timeout=300)
        incoming.write(json.dumps(payload)); incoming.flush(); incoming.channel.shutdown_write()
        report=json.loads(output.read()); code=output.channel.recv_exit_status()
        # Remove the private response before logging or persisting any report.
        report=protect_private_response(report,args.action,code)
        if args.action=='backup' and code==0:
            with client.open_sftp() as sftp:
                report=download_backups(sftp,report,manifest['private_release'])
        args.output.write_text(json.dumps(report,indent=2,ensure_ascii=False),encoding='utf-8')
        print(json.dumps(report))
        sys.exit(code)
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps(dict(error='employee_schema_operator_failed',type=type(error).__name__)))
        sys.exit(3)
