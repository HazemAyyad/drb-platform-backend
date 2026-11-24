"""Run an explicitly scoped new-staging bootstrap with no credentials in arguments."""
import argparse
import hashlib
import json
from pathlib import Path
import shlex
import sys

from check_databases import validate_profiles
from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new, exists


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('step', choices=['claim', 'central', 'tenants', 'catalog', 'activate'])
    parser.add_argument('--profiles', type=Path, required=True)
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--access', type=Path)
    args = parser.parse_args()
    profiles = json.loads(args.profiles.read_text(encoding='utf-8-sig'))
    validate_profiles(profiles)
    release = json.loads(args.release.read_text(encoding='utf-8'))
    if release['domain'] != DOMAIN or release['public_root'] != PUBLIC:
        raise ValueError('Unexpected staging scope')
    access = None
    if args.step in ['tenants', 'catalog', 'activate']:
        if not args.access:
            raise ValueError('Private access file required for synthetic accounts')
        access = json.loads(args.access.read_text(encoding='utf-8-sig'))
        if (access.get('domain') != DOMAIN
                or any(not isinstance(access.get(role, {}).get('password'), str)
                       or len(access[role]['password']) < 24 for role in ['admin', 'owner'])):
            raise ValueError('Invalid synthetic account file')
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417':
        raise ValueError('Unexpected hosting account')
    sources = {name: (Path(__file__).parent/name).read_bytes()
               for name in ['bootstrap_databases.php', 'initialize_tenants.php', 'seed_preview.php', 'activate_preview.php']}
    version = hashlib.sha256(b''.join(sources.values())).hexdigest()
    operator_dir = PRIVATE+'/shared/bootstrap-'+version
    target = operator_dir+'/bootstrap_databases.php'
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'],
                       password=identity.pop('password'), look_for_keys=False,
                       allow_agent=False, timeout=25, banner_timeout=45, auth_timeout=30)
        client.get_transport().set_keepalive(30)
        with client.open_sftp() as sftp:
            if sftp.normalize(PRIVATE) != PRIVATE or sftp.normalize(PRIVATE+'/shared') != PRIVATE+'/shared':
                raise ValueError('Private root must not resolve elsewhere')
            with sftp.open(PRIVATE+'/scope.json') as stream:
                if json.load(stream) != {'schema': 1, 'domain': DOMAIN, 'public_root': PUBLIC}:
                    raise ValueError('Private scope mismatch')
            with sftp.open(PUBLIC+'/index.php') as stream:
                if hashlib.sha256(stream.read()).hexdigest() != release['front_sha256']:
                    raise ValueError('Public gate changed; refusing bootstrap')
            if not exists(sftp, operator_dir):
                sftp.mkdir(operator_dir, mode=0o700)
            elif sftp.normalize(operator_dir) != operator_dir:
                raise ValueError('Linked operator directory')
            for name, code in sources.items():
                path = operator_dir+'/'+name
                if exists(sftp, path):
                    with sftp.open(path) as stream:
                        if stream.read() != code:
                            raise ValueError('Operator source mismatch')
                else:
                    write_new(sftp, path, code, 0o600)
        command = '/opt/alt/php83/usr/bin/php -d display_errors=0 -d log_errors=0 '+shlex.quote(target)+' '+args.step
        incoming, output, error = client.exec_command(command, timeout=900)
        incoming.write(json.dumps({'profiles': profiles, 'release': release, 'access': access}))
        incoming.flush()
        incoming.channel.shutdown_write()
        results = []
        for line in output:
            result = json.loads(line)
            results.append(result)
            print(json.dumps(result, ensure_ascii=True), flush=True)
        status = output.channel.recv_exit_status()
        args.output.write_text(json.dumps({'step': args.step, 'exit_code': status, 'results': results}, indent=2), encoding='utf-8')
        if not results:
            print('{"error":"operator_returned_no_report"}')
            return 3
        return status
    finally:
        client.close()


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Exception as error:
        print(json.dumps({'error': 'bootstrap_failed', 'type': type(error).__name__}))
        sys.exit(3)
