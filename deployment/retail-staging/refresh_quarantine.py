"""Import a validated fresh dump into the named empty quarantine, never the active DB."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import shlex
import stat
import sys
from deploy_files import PRIVATE, write_new
from deploy_runtime import validate_manifest, git, expected_hash

DATABASE = 'u227071417_rp_drbike_next'


def migration_sources(manifest):
    names = git('ls-tree', '-r', '--name-only', 'HEAD', 'database/migrations').decode().splitlines()
    selected = [name for name in names if Path(name).name >= '2026_11_20_000001_complete_tenant_baseline_columns.php']
    if len(selected) != 24:
        raise ValueError('refresh_migration_scope_requires_review')
    result = {}
    for name in selected:
        digest = hashlib.sha256(git('show', 'HEAD:'+name)).hexdigest()
        if expected_hash(manifest, name) != digest:
            raise ValueError('deploy_exact_refresh_migrations_first')
        result[Path(name).stem] = digest
    return result


def artifacts(directory):
    if directory.is_symlink() or not directory.is_dir():
        raise ValueError('regular_refresh_directory_required')
    for name in ['refresh-plan.json', 'source-manifest.json', 'validated.sql.gz']:
        path = directory/name
        if path.is_symlink() or not path.is_file():
            raise ValueError('regular_refresh_artifacts_required')
    plan = json.loads((directory/'refresh-plan.json').read_text(encoding='utf-8'))
    snapshot = json.loads((directory/'source-manifest.json').read_text(encoding='utf-8'))
    if (plan.get('purpose') != 'reviewed_final_refresh' or plan.get('target_database') != DATABASE
            or snapshot.get('purpose') != 'quarantined_legacy_snapshot'
            or not re.fullmatch('[a-f0-9]{64}', snapshot.get('source_sha256', ''))
            or plan.get('source_sha256') != snapshot['source_sha256']
            or plan.get('artifact_sha256') != snapshot.get('gzip_sha256')):
        raise ValueError('reviewed_independent_refresh_required')
    archive = directory/'validated.sql.gz'
    with archive.open('rb') as stream:
        digest = hashlib.file_digest(stream, 'sha256').hexdigest()
    if archive.stat().st_size != snapshot['gzip_bytes'] or digest != snapshot['gzip_sha256']:
        raise ValueError('validated_refresh_archive_changed')
    return plan, snapshot, archive


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['preflight', 'import', 'verify', 'schema-plan', 'schema-apply'])
    parser.add_argument('--directory', type=Path, required=True)
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--review')
    args = parser.parse_args()
    if args.action in ['import', 'schema-apply'] and not re.fullmatch('[a-f0-9]{64}', args.review or ''):
        raise ValueError('explicit_refresh_review_required')
    plan, snapshot, archive = artifacts(args.directory)
    release = json.loads(args.release.read_text(encoding='utf-8'))
    validate_manifest(release)
    migrations = migration_sources(release) if args.action.startswith('schema-') else {}
    identity = json.load(sys.stdin)
    if (identity.get('username') != 'u227071417' or identity.get('database', {}).get('name') != DATABASE
            or identity['database'].get('username') != DATABASE):
        raise ValueError('independent_refresh_credentials_required')
    source = Path(__file__).with_suffix('.php').read_bytes()
    remote = PRIVATE+'/shared/refresh-quarantine-'+hashlib.sha256(source).hexdigest()+'.php'
    directory = PRIVATE+'/shared/refresh-'+snapshot['source_sha256'][:24]
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'], password=identity.pop('password'),
                       look_for_keys=False, allow_agent=False, timeout=25)
        with client.open_sftp() as sftp:
            sftp.get_channel().settimeout(45)
            if sftp.normalize(PRIVATE+'/shared') != PRIVATE+'/shared':
                raise ValueError('private_refresh_root_changed')
            try:
                with sftp.open(remote, 'rb') as stream:
                    if stream.read() != source:
                        raise ValueError('refresh_operator_changed')
            except FileNotFoundError:
                write_new(sftp, remote, source, 0o600)
            try:
                info = sftp.lstat(directory)
                if not stat.S_ISDIR(info.st_mode) or sftp.normalize(directory) != directory:
                    raise ValueError('private_refresh_directory_changed')
            except FileNotFoundError:
                sftp.mkdir(directory, 0o700)
            if args.action == 'import':
                target = directory+'/validated.sql.gz'
                try:
                    info = sftp.lstat(target)
                    if not stat.S_ISREG(info.st_mode) or info.st_size != snapshot['gzip_bytes']:
                        raise ValueError('remote_refresh_archive_changed')
                    with sftp.open(target, 'rb') as stream:
                        remote_hash = hashlib.sha256()
                        while chunk := stream.read(1024*1024):
                            remote_hash.update(chunk)
                        digest = remote_hash.hexdigest()
                    if digest != snapshot['gzip_sha256']:
                        raise ValueError('remote_refresh_archive_changed')
                except FileNotFoundError:
                    with sftp.open(target, 'wx') as outgoing, archive.open('rb') as incoming:
                        sftp.chmod(target, 0o600)
                        while chunk := incoming.read(1024*1024):
                            outgoing.write(chunk)
        payload = dict(action=args.action, release=release, plan=plan, snapshot=snapshot,
                       database=identity.pop('database'), review=args.review, migrations=migrations)
        incoming, output, errors = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 '+shlex.quote(remote), timeout=900)
        incoming.write(json.dumps(payload))
        incoming.flush()
        incoming.channel.shutdown_write()
        report = json.loads(output.read())
        errors.read()
        status = output.channel.recv_exit_status()
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8')
        print(json.dumps(report))
        sys.exit(status)
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        code = str(error) if isinstance(error, ValueError) and re.fullmatch('[a-z_]{1,90}', str(error)) else 'refresh_operator_failed'
        print(json.dumps(dict(error=code, type=type(error).__name__)))
        sys.exit(3)
