"""Run the private, claim-guarded retail staging runtime operator over SSH stdin."""
import argparse
import hashlib
import json
from pathlib import Path
import shlex
import sys

from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new
from deploy_runtime import validate_manifest

PUSHER_STORES = ['11111111-1111-4111-8111-111111111111', '33333333-3333-4333-8333-333333333333']


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['preflight', 'migrate', 'health', 'configure-fcm', 'configure-pusher', 'devices', 'push-test'])
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--service-account', type=Path)
    parser.add_argument('--pusher-settings', type=Path)
    parser.add_argument('--store', choices=PUSHER_STORES, default=PUSHER_STORES[0])
    parser.add_argument('--device-id')
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    validate_manifest(manifest)
    payload = dict(action=args.action, release=manifest)
    if args.action == 'configure-fcm':
        if not args.service_account:
            raise ValueError('private_service_account_required')
        service = json.loads(args.service_account.read_text(encoding='utf-8-sig'))
        if service.get('project_id') != 'doctor-bike-platform' or service.get('type') != 'service_account':
            raise ValueError('new_firebase_project_required')
        payload['service_account'] = service
    if args.action == 'push-test':
        payload['device_id'] = args.device_id
    if args.action == 'configure-pusher':
        if not args.pusher_settings:
            raise ValueError('private_pusher_settings_required')
        settings = json.loads(args.pusher_settings.read_text(encoding='utf-8-sig'))
        if set(settings) != {'app_id', 'key', 'secret', 'cluster'}:
            raise ValueError('unexpected_pusher_settings')
        payload['pusher_settings'] = settings
        payload['store_id'] = args.store
    identity = json.load(sys.stdin)
    if identity['username'] != 'u227071417':
        raise ValueError('unexpected_host_account')
    source = Path(__file__).with_suffix('.php').read_bytes()
    target = PRIVATE+'/shared/phase9-operator-'+hashlib.sha256(source).hexdigest()+'.php'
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
            with sftp.open(PRIVATE+'/scope.json', 'rb') as stream:
                if json.load(stream) != dict(schema=1, domain=DOMAIN, public_root=PUBLIC):
                    raise ValueError('scope_mismatch')
            try:
                with sftp.open(target, 'rb') as stream:
                    if stream.read() != source:
                        raise ValueError('operator_source_changed')
            except FileNotFoundError:
                write_new(sftp, target, source, 0o600)
        incoming, output, _ = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -d log_errors=0 '+shlex.quote(target), timeout=180)
        incoming.write(json.dumps(payload))
        incoming.flush()
        incoming.channel.shutdown_write()
        raw = output.read()
        code = output.channel.recv_exit_status()
        try:
            report = json.loads(raw)
        except Exception:
            raise ValueError('operator_returned_non_json') from None
        args.output.write_text(json.dumps(report, indent=2, ensure_ascii=False), encoding='utf-8')
        print(json.dumps(report, ensure_ascii=True))
        if code:
            sys.exit(code)
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps(dict(error='staging_runtime_operator_failed', type=type(error).__name__)))
        sys.exit(3)
