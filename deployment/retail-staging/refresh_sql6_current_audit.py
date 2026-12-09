"""Read-only audit of the bound SQL5 copy before planning SQL6 replacement in the same database."""
import argparse
import base64
import hashlib
import json
from pathlib import Path
import re
import shlex
import sys
from deploy_runtime import expected_hash, git, validate_manifest

SOURCES = ['app/Tenancy/Runtime/IntegrationConnections.php', 'app/Tenancy/Runtime/OwnedMetaTransport.php', 'config/platform_runtime.php']


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', required=True, type=Path)
    parser.add_argument('--snapshot', required=True, type=Path)
    args = parser.parse_args()
    snapshot = json.loads(args.snapshot.read_text(encoding='utf-8'))
    if snapshot.get('source_sha256') != '027a66ae9f9e810f55fd0304f132a2b41606199e9bdb596c77c8c43166b4f07b':
        raise ValueError('original_copy_manifest_required')
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    validate_manifest(manifest)
    sources = {}
    for name in SOURCES:
        sources[name] = hashlib.sha256(git('show', 'HEAD:'+name)).hexdigest()
        if expected_hash(manifest, name) != sources[name]:
            raise ValueError('deploy_reviewed_binding_sources_first')
    identity = json.load(sys.stdin)
    if identity['username'] != 'u227071417':
        raise ValueError('host_account_changed')
    operator = Path(__file__).with_suffix('.php').read_bytes()
    payload = dict(release=manifest, sources=sources,
                   action='preview', snapshot=snapshot)
    envelope = dict(source=base64.b64encode(operator[5:]).decode(), payload=payload)
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'],
                       password=identity.pop('password'), look_for_keys=False,
                       allow_agent=False, timeout=25)
        code = "$envelope=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);eval(base64_decode($envelope['source'],true));"
        incoming, output, errors = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -r '+shlex.quote(code), timeout=90)
        incoming.write(json.dumps(envelope))
        incoming.flush()
        incoming.channel.shutdown_write()
        raw = output.read()
        errors.read()
        status = output.channel.recv_exit_status()
        print(json.dumps(json.loads(raw)))
        sys.exit(status)
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps(dict(error='refresh_current_audit_failed', type=type(error).__name__)))
        sys.exit(3)
