"""Switch the prepared independent snapshot after an explicitly confirmed source freeze."""
import argparse
import base64
import hashlib
import json
from pathlib import Path
import re
import shlex
import sys
from bind_drbike import runner_source, forwarder
from deploy_files import PRIVATE
from deploy_runtime import validate_manifest


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['preview', 'apply'])
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--snapshot', type=Path, required=True)
    parser.add_argument('--previous-snapshot', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--source-frozen', action='store_true')
    parser.add_argument('--review')
    args = parser.parse_args()
    if not args.source_frozen or args.action == 'apply' and not re.fullmatch('[a-f0-9]{64}', args.review or ''):
        raise ValueError('confirmed_freeze_and_review_required')
    release = json.loads(args.release.read_text(encoding='utf-8')); validate_manifest(release)
    snapshot = json.loads(args.snapshot.read_text(encoding='utf-8')); previous = json.loads(args.previous_snapshot.read_text(encoding='utf-8'))
    if snapshot.get('source_sha256') != 'b67bb5f05e2735ae047367099687720f9fb2f8f38f4ee815d2d4f34ffa4f51ab':
        raise ValueError('reviewed_cutover_snapshot_required')
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417' or identity.get('database', {}).get('name') != 'u227071417_rp_drbike_next' or identity['database'].get('username') != 'u227071417_rp_drbike_next':
        raise ValueError('independent_cutover_credentials_required')
    before = runner_source()
    if hashlib.sha256(before).hexdigest() != '1827360e309400d06938c3f698c05ce293881807e35b2c1b268106d4baf3f200':
        raise ValueError('reviewed_cutover_runner_required')
    after = before.replace(b"'doctor_bike_preview' => 'u227071417_rp_drbike_new'", b"'doctor_bike_preview' => 'u227071417_rp_drbike_next'")
    before_hash = hashlib.sha256(before).hexdigest(); after_hash = hashlib.sha256(after).hexdigest()
    root = Path(__file__).parent
    envelope = {key: base64.b64encode((root/name).read_bytes()[5:]).decode() for key, name in dict(
        source='refresh_cutover.php',review_library='refresh_overlay_preview.php',media_library='refresh_media_delta.php',
        merge_library='refresh_merge.php',quarantine_library='refresh_quarantine.php').items()}
    envelope['payload'] = dict(action='preview',cutover_action=args.action,source_frozen=args.source_frozen,review=args.review,release=release,
        snapshot=snapshot,previous_snapshot=previous,database=identity.pop('database'),before_runner=base64.b64encode(before).decode(),after_runner=base64.b64encode(after).decode(),
        before_shim=forwarder(PRIVATE+'/shared/retail-runtime-push-'+before_hash+'.php',before_hash).decode(),after_shim=forwarder(PRIVATE+'/shared/retail-runtime-push-'+after_hash+'.php',after_hash).decode())
    import paramiko
    client = paramiko.SSHClient(); client.load_host_keys(str(Path.home()/'.ssh/known_hosts')); client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40',port=65002,username=identity['username'],password=identity.pop('password'),look_for_keys=False,allow_agent=False,timeout=25)
        code = "$envelope=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);eval(base64_decode($envelope['source'],true));"
        incoming,output,errors = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -r '+shlex.quote(code),timeout=180)
        incoming.write(json.dumps(envelope)); incoming.flush(); incoming.channel.shutdown_write()
        report = json.loads(output.read()); errors.read(); status = output.channel.recv_exit_status()
        if status == 0 and args.action == 'apply' and report.get('application_bound') is True:
            incoming,output,errors = client.exec_command('/opt/alt/php83/usr/bin/php '+shlex.quote(PRIVATE+'/shared/retail-runtime-push-'+after_hash+'.php')+' --dry-run',timeout=90)
            incoming.close(); health = json.loads(output.read()); errors.read(); runtime_status = output.channel.recv_exit_status()
            report['runtime_verification'] = health
            if runtime_status or health.get('identity_verified') is not True: status = 3
        args.output.write_text(json.dumps(report,indent=2),encoding='utf-8'); print(json.dumps(report)); sys.exit(status)
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps(dict(error='refresh_cutover_failed',type=type(error).__name__))); sys.exit(3)
