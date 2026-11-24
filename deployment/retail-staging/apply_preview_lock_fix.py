"""Deploy only the reviewed two-file lock fix to the owned staging release."""
import argparse
import hashlib
import json
from pathlib import Path
import shlex
import stat
import subprocess
import sys
import uuid

from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new

FILES = ['app/Tenancy/Operations/StoreOperationLock.php',
         'app/Services/Storefront/StorefrontAccess.php']
ROOT = Path(__file__).resolve().parents[2]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', type=Path, required=True)
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    release = manifest['private_release']
    if (manifest['domain'] != DOMAIN or manifest['public_root'] != PUBLIC
            or not release.startswith(PRIVATE+'/releases/') or '..' in release):
        raise ValueError('Unexpected staging scope')
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip()
    payloads = {}
    for name in FILES:
        previous = subprocess.check_output(['git', 'show', manifest['source_revision']+':'+name], cwd=ROOT)
        source = subprocess.check_output(['git', 'show', revision+':'+name], cwd=ROOT)
        if (ROOT/name).read_bytes().replace(b'\r\n', b'\n') != source:
            raise ValueError('Uncommitted source changes')
        payloads[name] = (previous, source)
    identity = json.load(sys.stdin)
    if identity['username'] != 'u227071417':
        raise ValueError('Unexpected hosting account')
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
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
                activation = json.load(stream)
                if activation['domain'] != DOMAIN or activation['release'] != release.split('/')[-1]:
                    raise ValueError('Active staging identity changed')
            # Inspect every target before changing either file.
            for name, (previous, source) in payloads.items():
                if not stat.S_ISREG(sftp.lstat(release+'/'+name).st_mode):
                    raise ValueError('Target must be a regular source file')
                with sftp.open(release+'/'+name) as stream:
                    if stream.read() != previous:
                        raise ValueError('Source baseline changed: '+name)
            run = uuid.uuid4().hex
            backup = PRIVATE+'/shared/lock-fix-'+run
            sftp.mkdir(backup, mode=0o700)
            for index, (name, (previous, source)) in enumerate(payloads.items()):
                write_new(sftp, backup+'/'+str(index)+'-before.php', previous, 0o600)
                write_new(sftp, backup+'/'+str(index)+'-next.php', source, 0o600)
        for index in range(len(FILES)):
            incoming, output, error = client.exec_command('/opt/alt/php83/usr/bin/php -l '+shlex.quote(backup+'/'+str(index)+'-next.php'))
            incoming.close()
            if output.channel.recv_exit_status() != 0:
                raise ValueError('Remote PHP syntax failed')
        with client.open_sftp() as sftp:
            for index, (name, (previous, source)) in enumerate(payloads.items()):
                with sftp.open(release+'/'+name) as stream:
                    if stream.read() != previous:
                        raise ValueError('Source changed before update')
                sftp.posix_rename(backup+'/'+str(index)+'-next.php', release+'/'+name)
            patch = {'revision': revision, 'purpose': 'bounded-storefront-operation-lock-wait',
                     'database_operations': False, 'files': {name: hashlib.sha256(source).hexdigest()
                                                           for name, (_, source) in payloads.items()}}
            manifest.setdefault('runtime_patches', []).append(patch)
            metadata = backup+'/release-next.json'
            write_new(sftp, metadata, json.dumps(manifest, indent=2).encode(), 0o600)
            sftp.posix_rename(metadata, release+'/staging-release.json')
        args.release.write_text(json.dumps(manifest, indent=2), encoding='utf-8')
        print(json.dumps({'domain': DOMAIN, 'patch': patch, 'private_backup': backup}))
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps({'error': 'scoped_lock_fix_failed', 'type': type(error).__name__}))
        sys.exit(3)
