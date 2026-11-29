"""Claim-guarded employee schema preflight/apply in the two synthetic staging databases only."""
import argparse
import hashlib
import json
from pathlib import Path
import shlex
import sys
from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new
from deploy_runtime import EMPLOYEE_MIGRATIONS, git, validate_manifest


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


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['preflight', 'migrate'])
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    validate_manifest(manifest)
    payload = dict(action=args.action, release=manifest, migrations=migration_payload(manifest))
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
