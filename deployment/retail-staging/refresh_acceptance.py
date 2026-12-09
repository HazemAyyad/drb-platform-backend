"""Read real owner endpoints after cutover using disposable authentication metadata."""
import argparse
import base64
import json
from pathlib import Path
import shlex
import sys
from deploy_runtime import validate_manifest


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--principal-email', required=True)
    parser.add_argument('--employee-images', action='store_true')
    parser.add_argument('--dashboard-reads', action='store_true')
    parser.add_argument('--daily-session-reads', action='store_true')
    args = parser.parse_args()
    release = json.loads(args.release.read_text(encoding='utf-8')); validate_manifest(release)
    identity = json.load(sys.stdin)
    if identity.get('username') != 'u227071417': raise ValueError('acceptance_host_account_changed')
    root = Path(__file__).parent
    binding = (root/'bind_drbike.php').read_bytes().split(b'$central=null;$committed=false;')[0]
    if not binding.startswith(b'<?php') or b'function bdHttp(' not in binding or b'try {' in binding.split(b'function bdReadChecks')[0]:
        raise ValueError('acceptance_helper_scope_changed')
    envelope = dict(source=base64.b64encode(Path(__file__).with_suffix('.php').read_bytes()[5:]).decode(),
        binding_helpers=base64.b64encode(binding[5:]).decode(),owner_helpers=base64.b64encode((root/'bound_owner.php').read_bytes()[5:]).decode(),
        payload=dict(release=release,principal_email=args.principal_email,probe='daily-session-reads' if args.daily_session_reads else 'dashboard-reads' if args.dashboard_reads else 'employee-images' if args.employee_images else 'owner'))
    import paramiko
    client = paramiko.SSHClient(); client.load_host_keys(str(Path.home()/'.ssh/known_hosts')); client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40',port=65002,username=identity['username'],password=identity.pop('password'),look_for_keys=False,allow_agent=False,timeout=25)
        code = "$envelope=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);eval(base64_decode($envelope['source'],true));"
        incoming,output,errors = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -r '+shlex.quote(code),timeout=900)
        incoming.write(json.dumps(envelope)); incoming.flush(); incoming.channel.shutdown_write()
        report = json.loads(output.read()); errors.read(); status = output.channel.recv_exit_status()
        args.output.write_text(json.dumps(report,indent=2),encoding='utf-8')
        checks = report.get('checks',[])
        if args.employee_images or args.dashboard_reads or args.daily_session_reads:
            print(json.dumps(report))
            sys.exit(status or (1 if args.daily_session_reads and (not checks or any(not c.get('passed') for c in checks)) else 0))
        print(json.dumps(dict(error=report.get('error'),store_count=report.get('store_count'),checks=len(checks),
            passed=sum(c.get('http_status') == 200 and c.get('body_status') == 'success' for c in checks),
            failures=[c for c in checks if c.get('http_status') != 200 or c.get('body_status') != 'success'],business_mutations=report.get('business_mutations'))))
        sys.exit(status)
    finally:
        client.close()


if __name__ == '__main__':
    try: main()
    except Exception as error:
        print(json.dumps(dict(error='refresh_acceptance_failed',type=type(error).__name__))); sys.exit(3)
