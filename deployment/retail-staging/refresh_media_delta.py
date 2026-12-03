"""Review and stage only newly referenced media; do not modify a database or original file."""
import argparse
import base64
import json
from pathlib import Path
import re
import shlex
import sys
from deploy_runtime import validate_manifest


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['preview', 'copy'])
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--review')
    args = parser.parse_args()
    if args.action == 'copy' and not re.fullmatch('[a-f0-9]{64}', args.review or ''):
        raise ValueError('explicit_delta_review_required')
    release = json.loads(args.release.read_text(encoding='utf-8')); validate_manifest(release)
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417' or identity.get('database', {}).get('name') != 'u227071417_rp_drbike_next' or identity['database'].get('username') != 'u227071417_rp_drbike_next':
        raise ValueError('independent_delta_credentials_required')
    source = Path(__file__).with_suffix('.php').read_bytes()
    library = Path(__file__).with_name('refresh_overlay_preview.php').read_bytes()
    envelope = dict(source=base64.b64encode(source[5:]).decode(), review_library=base64.b64encode(library[5:]).decode(),
                    payload=dict(action='preview', media_action=args.action, review=args.review, release=release, database=identity.pop('database')))
    import paramiko
    client = paramiko.SSHClient(); client.load_host_keys(str(Path.home()/'.ssh/known_hosts')); client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'], password=identity.pop('password'), look_for_keys=False, allow_agent=False, timeout=25)
        code = "$envelope=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);eval(base64_decode($envelope['source'],true));"
        incoming, output, errors = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -r '+shlex.quote(code), timeout=600)
        incoming.write(json.dumps(envelope)); incoming.flush(); incoming.channel.shutdown_write()
        report = json.loads(output.read()); errors.read(); status = output.channel.recv_exit_status()
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8'); print(json.dumps(report)); sys.exit(status)
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps(dict(error='refresh_media_delta_failed', type=type(error).__name__))); sys.exit(3)
