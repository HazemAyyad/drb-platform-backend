"""Check only the three explicitly assigned NEW staging databases, without DDL.

SSH authentication arrives on stdin; new DB passwords come from a private local
JSON file and are sent only on the encrypted command stdin. Neither is logged.
"""
import argparse
import base64
import json
from pathlib import Path
import shlex
import sys

EXPECTED = {'central': 'u227071417_rp_central',
            'doctor_bike_preview': 'u227071417_rp_bike',
            'altamayoz_preview': 'u227071417_rp_tamayoz'}


def validate_profiles(profiles):
    if profiles.get('domain') != 'retail-platform.dr-bike.shop':
        raise ValueError('Unexpected staging domain')
    for role, name in EXPECTED.items():
        profile = profiles.get(role, {})
        if (profile.get('database') != name or profile.get('username') != name
                or profile.get('host') != 'localhost' or profile.get('port') != 3306
                or not isinstance(profile.get('password'), str) or not profile['password']
                or any(c in profile['password'] for c in '\r\n\x00')):
            raise ValueError('Unexpected or incomplete NEW database profile: '+role)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--profiles', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--transport', choices=['socket', 'tcp'], default='socket')
    args = parser.parse_args()
    profiles = json.loads(args.profiles.read_text(encoding='utf-8-sig'))
    validate_profiles(profiles)
    profiles['transport'] = args.transport
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417':
        raise ValueError('Unexpected SSH account')
    code = (Path(__file__).parent/'database_preflight.php').read_bytes()
    encoded = base64.b64encode(code.removeprefix(b'<?php')).decode('ascii')
    command = '/opt/alt/php83/usr/bin/php -r '+shlex.quote(
        "eval(base64_decode('"+encoded+"'));" )
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'],
                       password=identity.pop('password'), look_for_keys=False,
                       allow_agent=False, timeout=25, banner_timeout=45, auth_timeout=30)
        incoming, output, error = client.exec_command(command, timeout=75)
        incoming.write(json.dumps(profiles, ensure_ascii=True))
        incoming.flush()
        incoming.channel.shutdown_write()
        raw = output.read().decode('utf-8')
        # Do not print stderr/tracebacks: an unexpected exception could contain a secret.
        status = output.channel.recv_exit_status()
        result = json.loads(raw)
        args.output.write_text(json.dumps(result, indent=2), encoding='utf-8')
        print(json.dumps(result, indent=2))
        return status
    finally:
        client.close()


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Exception as error:
        print(json.dumps({'error': 'preflight_failed', 'type': type(error).__name__}))
        sys.exit(3)
