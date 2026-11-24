"""Apply only the three reviewed owner-policy files to the isolated staging release."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import shlex
import stat
import subprocess
import sys
import uuid

from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new

ROOT = Path(__file__).resolve().parents[2]
FILES = ['app/Http/Controllers/API/OnlineStore/SalesPolicyController.php', 'routes/api.php', 'config/platform.php']


def source(revision, name, optional=False):
    if optional and subprocess.run(['git', 'cat-file', '-e', revision+':'+name], cwd=ROOT, capture_output=True).returncode:
        return None
    return subprocess.check_output(['git', 'show', revision+':'+name], cwd=ROOT)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', type=Path, required=True)
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    release = manifest['private_release']
    if (manifest['domain'] != DOMAIN or manifest['public_root'] != PUBLIC
            or not re.fullmatch(re.escape(PRIVATE)+r'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}', release)):
        raise ValueError('Unexpected staging scope')
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip()
    payloads = {}
    for name in FILES:
        before = source(manifest['source_revision'], name, optional=True)
        after = source(revision, name)
        if (ROOT/name).read_bytes().replace(b'\r\n', b'\n') != after:
            raise ValueError('Uncommitted source changes')
        payloads[name] = (before, after)
    identity = json.load(sys.stdin)
    if identity['username'] != 'u227071417':
        raise ValueError('Unexpected hosting account')
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())

    def check_target(sftp, name, before):
        path = release+'/'+name
        if sftp.normalize(path.rsplit('/', 1)[0]) != path.rsplit('/', 1)[0]:
            raise ValueError('Linked source parent')
        try:
            info = sftp.lstat(path)
        except FileNotFoundError:
            if before is None:
                return
            raise
        if before is None or not stat.S_ISREG(info.st_mode):
            raise ValueError('Unexpected source target')
        with sftp.open(path) as stream:
            if stream.read() != before:
                raise ValueError('Source baseline changed: '+name)

    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'], password=identity.pop('password'),
                       look_for_keys=False, allow_agent=False, timeout=25, banner_timeout=45, auth_timeout=30)
        with client.open_sftp() as sftp:
            for path in [PRIVATE, PRIVATE+'/shared', PUBLIC, release]:
                if sftp.normalize(path) != path:
                    raise ValueError('Linked staging scope')
            with sftp.open(PRIVATE+'/scope.json') as stream:
                if json.load(stream) != {'schema': 1, 'domain': DOMAIN, 'public_root': PUBLIC}:
                    raise ValueError('Private scope mismatch')
            with sftp.open(release+'/staging-release.json') as stream:
                if json.load(stream) != manifest:
                    raise ValueError('Remote release metadata changed')
            with sftp.open(PRIVATE+'/shared/active-release.json') as stream:
                active = json.load(stream)
                if active['domain'] != DOMAIN or active['release'] != release.split('/')[-1]:
                    raise ValueError('Active staging identity changed')
            for name, (before, _) in payloads.items():
                check_target(sftp, name, before)
            backup = PRIVATE+'/shared/owner-policy-'+uuid.uuid4().hex
            sftp.mkdir(backup, mode=0o700)
            write_new(sftp, backup+'/manifest-before.json', json.dumps(manifest, indent=2).encode(), 0o600)
            for index, (_, (before, after)) in enumerate(payloads.items()):
                if before is not None:
                    write_new(sftp, backup+'/'+str(index)+'-before.php', before, 0o600)
                write_new(sftp, backup+'/'+str(index)+'-next.php', after, 0o600)
        for index in range(len(FILES)):
            incoming, output, error = client.exec_command('/opt/alt/php83/usr/bin/php -l '+shlex.quote(backup+'/'+str(index)+'-next.php'))
            incoming.close()
            if output.channel.recv_exit_status() != 0:
                raise ValueError('Remote PHP syntax failed')
        with client.open_sftp() as sftp:
            # New controller first, route second, allowlist last: intermediate requests fail closed.
            for index, (name, (before, _)) in enumerate(payloads.items()):
                check_target(sftp, name, before)
                sftp.posix_rename(backup+'/'+str(index)+'-next.php', release+'/'+name)
            patch = {'revision': revision, 'purpose': 'owner-store-sales-quantity-policy', 'database_operations': False,
                     'files': {name: hashlib.sha256(after).hexdigest() for name, (_, after) in payloads.items()}}
            manifest.setdefault('runtime_patches', []).append(patch)
            write_new(sftp, backup+'/manifest-next.json', json.dumps(manifest, indent=2).encode(), 0o600)
            sftp.posix_rename(backup+'/manifest-next.json', release+'/staging-release.json')
        args.release.write_text(json.dumps(manifest, indent=2), encoding='utf-8')
        print(json.dumps({'domain': DOMAIN, 'patch': patch, 'private_backup': backup}))
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps({'error': 'scoped_owner_policy_failed', 'type': type(error).__name__}))
        sys.exit(3)
