"""Back up only the bound Doctor Bike platform database before an in-place SQL6 plan."""
import argparse
import base64
import hashlib
import json
from pathlib import Path
import shlex
import sys
from deploy_runtime import expected_hash, git, validate_manifest
from refresh_sql6_current_audit import SOURCES


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--previous-manifest', type=Path, required=True)
    parser.add_argument('--incoming-manifest', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    release = json.loads(args.release.read_text(encoding='utf-8')); validate_manifest(release)
    previous = json.loads(args.previous_manifest.read_text(encoding='utf-8')); incoming = json.loads(args.incoming_manifest.read_text(encoding='utf-8'))
    if previous.get('source_sha256') != '027a66ae9f9e810f55fd0304f132a2b41606199e9bdb596c77c8c43166b4f07b' or incoming.get('source_sha256') != 'a5eb4e6eb87062f162660da01ef3e0a3b07c3df25248823ab76e27d6736a3bdf':
        raise ValueError('reviewed_sql6_manifests_required')
    sources = {name:hashlib.sha256(git('show','HEAD:'+name)).hexdigest() for name in SOURCES}
    if any(expected_hash(release,name) != value for name,value in sources.items()): raise ValueError('sql6_deployed_sources_changed')
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417': raise ValueError('sql6_host_account_changed')
    root = Path(__file__).parent
    envelope = dict(source=base64.b64encode(Path(__file__).with_suffix('.php').read_bytes()[5:]).decode(),
        current_library=base64.b64encode((root/'refresh_sql6_current_audit.php').read_bytes()[5:]).decode(),
        payload=dict(action='preview',operation='backup-current',release=release,snapshot=previous,sources=sources,incoming_sha256=incoming['source_sha256']))
    import paramiko
    client = paramiko.SSHClient(); client.load_host_keys(str(Path.home()/'.ssh/known_hosts')); client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40',port=65002,username=identity['username'],password=identity.pop('password'),look_for_keys=False,allow_agent=False,timeout=25)
        code = "$envelope=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);eval(base64_decode($envelope['source'],true));"
        incoming_stream,output,errors = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -r '+shlex.quote(code),timeout=240)
        incoming_stream.write(json.dumps(envelope)); incoming_stream.flush(); incoming_stream.channel.shutdown_write()
        report = json.loads(output.read()); errors.read(); status = output.channel.recv_exit_status()
        args.output.write_text(json.dumps(report,indent=2),encoding='utf-8'); print(json.dumps(report)); sys.exit(status)
    finally:
        client.close()


if __name__ == '__main__':
    try: main()
    except Exception as error:
        print(json.dumps(dict(error='sql6_backup_failed',type=type(error).__name__))); sys.exit(3)
