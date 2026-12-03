"""Prepare platform overlays on the verified unbound next database; never switches stores."""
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
    parser.add_argument('action', choices=['preview', 'apply', 'recovery-plan', 'recovery-archive'])
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--snapshot', type=Path, required=True)
    parser.add_argument('--previous-snapshot', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--media-review', required=True)
    parser.add_argument('--review')
    args = parser.parse_args()
    if not re.fullmatch('[a-f0-9]{64}', args.media_review) or args.action in ['apply', 'recovery-archive'] and not re.fullmatch('[a-f0-9]{64}', args.review or ''):
        raise ValueError('explicit_merge_review_required')
    release = json.loads(args.release.read_text(encoding='utf-8')); validate_manifest(release)
    snapshot = json.loads(args.snapshot.read_text(encoding='utf-8'))
    previous = json.loads(args.previous_snapshot.read_text(encoding='utf-8'))
    if snapshot.get('source_sha256') != 'b67bb5f05e2735ae047367099687720f9fb2f8f38f4ee815d2d4f34ffa4f51ab':
        raise ValueError('reviewed_merge_snapshot_required')
    if previous.get('source_sha256') != '2b0efafe9de55384a7fbf0d1e01160b9ad77a406fe285197f973297b27aa48b3':
        raise ValueError('reviewed_previous_snapshot_required')
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417' or identity.get('database', {}).get('name') != 'u227071417_rp_drbike_next' or identity['database'].get('username') != 'u227071417_rp_drbike_next':
        raise ValueError('independent_merge_credentials_required')
    root = Path(__file__).parent
    envelope = {key: base64.b64encode((root/name).read_bytes()[5:]).decode() for key, name in dict(
        source='refresh_merge.php', review_library='refresh_overlay_preview.php', media_library='refresh_media_delta.php', quarantine_library='refresh_quarantine.php').items()}
    envelope['payload'] = dict(action='preview', merge_action=args.action, release=release, snapshot=snapshot, previous_snapshot=previous,
                               review=args.review, media_review=args.media_review, database=identity.pop('database'))
    import paramiko
    client = paramiko.SSHClient(); client.load_host_keys(str(Path.home()/'.ssh/known_hosts')); client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'], password=identity.pop('password'), look_for_keys=False, allow_agent=False, timeout=25)
        code = "$envelope=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);eval(base64_decode($envelope['source'],true));"
        incoming, output, errors = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -r '+shlex.quote(code), timeout=180)
        incoming.write(json.dumps(envelope)); incoming.flush(); incoming.channel.shutdown_write()
        report = json.loads(output.read()); errors.read(); status = output.channel.recv_exit_status()
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8'); print(json.dumps(report)); sys.exit(status)
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps(dict(error='refresh_merge_failed', type=type(error).__name__))); sys.exit(3)
