"""Preview or add synthetic in-app campaign/inbox fixtures in claimed staging only."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import shlex
import sys
import uuid

from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new


def validate_manifest(manifest):
    release = manifest.get('private_release', '')
    if (manifest.get('domain') != DOMAIN or manifest.get('public_root') != PUBLIC
            or not re.fullmatch(re.escape(PRIVATE)+r'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}', release)):
        raise ValueError('Unexpected release scope')
    return release


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--mode', choices=['begin','price','stock','hidden','maintenance','restore'], required=True)
    parser.add_argument('--snapshot', type=Path)
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    release = validate_manifest(manifest)
    sources = {name: Path(__file__).with_name(name).read_bytes()
               for name in ['device_checkout_operator.php', 'device_checkout_edges.php', 'device_engagement_fixtures.php']}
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
        operator = PRIVATE+'/shared/device-checkout-'+uuid.uuid4().hex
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
            for name, source in sources.items():
                write_new(sftp, operator+'/'+name, source, 0o600)
                with sftp.open(operator+'/'+name, 'rb') as stream:
                    if hashlib.sha256(stream.read()).digest() != hashlib.sha256(source).digest():
                        raise ValueError('Operator checksum mismatch')
        for name in sources:
            incoming, output, error = client.exec_command('/opt/alt/php83/usr/bin/php -l '+shlex.quote(operator+'/'+name))
            incoming.close()
            if output.channel.recv_exit_status() != 0:
                raise ValueError('Remote syntax check failed')
        incoming, output, error = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -d log_errors=0 '
                                                       +shlex.quote(operator+'/device_checkout_operator.php'), timeout=150)
        payload = {'release': manifest, 'operator': operator, 'mode': args.mode}
        if args.mode != 'begin':
            previous = json.loads(args.snapshot.read_text(encoding='utf-8'))['result']
            payload.update({k: previous[k] for k in ['snapshot', 'snapshot_sha256']})
        incoming.write(json.dumps(payload))
        incoming.flush()
        incoming.channel.shutdown_write()
        report = json.loads(output.read().decode())
        status = output.channel.recv_exit_status()
        report['private_operator'] = operator
        report['source_sha256'] = {name: hashlib.sha256(source).hexdigest() for name, source in sources.items()}
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8')
        print(json.dumps(report))
        return 0 if status == 0 and report.get('complete') else 2
    finally:
        client.close()


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Exception as error:
        print(json.dumps({'complete': False, 'error': 'scoped_device_engagement_failed', 'type': type(error).__name__}))
        sys.exit(2)
