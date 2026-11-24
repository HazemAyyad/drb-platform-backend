"""Install a valid synthetic MP4 fixture in the two claimed staging shops only."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import shlex
import sys
import uuid

from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--video', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    release = manifest['private_release']
    if (manifest['domain'] != DOMAIN or manifest['public_root'] != PUBLIC
            or not re.fullmatch(re.escape(PRIVATE)+r'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}', release)):
        raise ValueError('Unexpected release scope')
    video = args.video.read_bytes()
    if not 1024 < len(video) < 5242880 or video[4:8] != b'ftyp':
        raise ValueError('A small, valid MP4 fixture is required')
    digest = hashlib.sha256(video).hexdigest()
    source = Path(__file__).with_suffix('.php').read_bytes()
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417':
        raise ValueError('Unexpected SSH identity')
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'], password=identity.pop('password'),
                       look_for_keys=False, allow_agent=False, timeout=25, banner_timeout=45, auth_timeout=30)
        operator = PRIVATE+'/shared/device-media-'+uuid.uuid4().hex
        with client.open_sftp() as sftp:
            for path in [PRIVATE, PRIVATE+'/shared', PUBLIC, release]:
                if sftp.normalize(path) != path:
                    raise ValueError('Linked staging scope')
            with sftp.open(PRIVATE+'/scope.json') as stream:
                if json.load(stream) != {'schema': 1, 'domain': DOMAIN, 'public_root': PUBLIC}:
                    raise ValueError('Scope changed')
            with sftp.open(release+'/staging-release.json') as stream:
                if json.load(stream) != manifest:
                    raise ValueError('Release changed')
            with sftp.open(PRIVATE+'/shared/active-release.json') as stream:
                active = json.load(stream)
                if active['domain'] != DOMAIN or active['release'] != release.split('/')[-1]:
                    raise ValueError('Activation changed')
            sftp.mkdir(operator, mode=0o700)
            write_new(sftp, operator+'/seed_device_media.php', source, 0o600)
            write_new(sftp, operator+'/qa-motion.mp4', video, 0o600)
        incoming, output, error = client.exec_command('/opt/alt/php83/usr/bin/php -l '+shlex.quote(operator+'/seed_device_media.php'))
        incoming.close()
        if output.channel.recv_exit_status() != 0:
            raise ValueError('Remote syntax check failed')
        incoming, output, error = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -d log_errors=0 '
                                                       +shlex.quote(operator+'/seed_device_media.php'), timeout=120)
        incoming.write(json.dumps({'release': manifest, 'operator': operator, 'sha256': digest}))
        incoming.flush()
        incoming.channel.shutdown_write()
        report = json.loads(output.read().decode())
        status = output.channel.recv_exit_status()
        report['private_operator'] = operator
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8')
        print(json.dumps(report))
        if status != 0 or not report.get('complete'):
            return 2
        return 0
    finally:
        client.close()


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Exception as error:
        print(json.dumps({'complete': False, 'error': 'scoped_device_media_failed', 'type': type(error).__name__}))
        sys.exit(2)
