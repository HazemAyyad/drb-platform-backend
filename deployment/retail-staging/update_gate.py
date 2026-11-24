"""Atomically update only the proven retail-staging front controller and metadata."""
import argparse
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import re
import stat
import sys
import uuid

from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new, TEMPLATE_ROOT


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--revision', required=True)
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    release = manifest['private_release']
    if (manifest['domain'] != DOMAIN or manifest['public_root'] != PUBLIC
            or not re.fullmatch(re.escape(PRIVATE)+r'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}', release)
            or not re.fullmatch('[a-f0-9]{40}', args.revision)):
        raise ValueError('Gate update scope mismatch')
    identity = json.load(sys.stdin)
    if identity['username'] != 'u227071417':
        raise ValueError('Unexpected hosting account')
    front = (TEMPLATE_ROOT/'index.php').read_text(encoding='utf-8').replace('__PRIVATE_ROOT__', PRIVATE).replace('__RELEASE_PATH__', release).replace('__SOURCE_REVISION__', manifest['source_revision']).encode()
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
                    raise ValueError('Unexpected linked staging path')
            for path in [PUBLIC+'/index.php', release+'/staging-release.json']:
                if not stat.S_ISREG(sftp.lstat(path).st_mode):
                    raise ValueError('Gate and manifest must be regular owned files')
            with sftp.open(PRIVATE+'/scope.json') as stream:
                if json.load(stream) != {'schema': 1, 'domain': DOMAIN, 'public_root': PUBLIC}:
                    raise ValueError('Private scope mismatch')
            with sftp.open(PUBLIC+'/index.php') as stream:
                old_front = stream.read()
            with sftp.open(release+'/staging-release.json') as stream:
                old_manifest = stream.read()
            if hashlib.sha256(old_front).hexdigest() != manifest['front_sha256'] or json.loads(old_manifest) != manifest:
                raise ValueError('Gate or release changed')
            run = uuid.uuid4().hex
            write_new(sftp, PRIVATE+'/shared/gate-backup-'+run+'.php', old_front, 0o600)
            write_new(sftp, PRIVATE+'/shared/gate-manifest-backup-'+run+'.json', old_manifest, 0o600)
            manifest.update(front_sha256=hashlib.sha256(front).hexdigest(), gate_source_revision=args.revision,
                            gate_updated_at=datetime.now(timezone.utc).isoformat())
            next_front = PRIVATE+'/shared/gate-next-'+run+'.php'
            next_manifest = PRIVATE+'/shared/gate-manifest-next-'+run+'.json'
            write_new(sftp, next_front, front, 0o644)
            write_new(sftp, next_manifest, json.dumps(manifest, indent=2).encode(), 0o600)
            with sftp.open(PUBLIC+'/index.php') as stream:
                if stream.read() != old_front:
                    raise ValueError('Gate changed before replacement')
            sftp.posix_rename(next_manifest, release+'/staging-release.json')
            sftp.posix_rename(next_front, PUBLIC+'/index.php')
        args.release.write_text(json.dumps(manifest, indent=2), encoding='utf-8')
        print(json.dumps({'domain': DOMAIN, 'gate_updated': True, 'front_sha256': manifest['front_sha256'],
                          'application_revision': manifest['source_revision'], 'gate_revision': args.revision}))
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps({'error': 'gate_update_failed', 'type': type(error).__name__}))
        sys.exit(3)
