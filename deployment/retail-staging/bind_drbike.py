"""Bind only the prepared Doctor Bike snapshot; credentials arrive on stdin."""
import argparse
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import re
import shlex
import sys

from deploy_files import PRIVATE, write_new
from deploy_runtime import validate_manifest
from legacy_snapshot import operator_sources, media_sources


OLD_RUNNER_HASH = '18abed8ea7ffc5cff6490b3d37e01e7d92766782dd71ca3016bd37694b6dc9ed'


def runner_source():
    source = Path(__file__).with_name('runtime_tick.php').read_bytes()
    old = b"'doctor_bike_preview' => 'u227071417_rp_bike'"
    new = b"'doctor_bike_preview' => 'u227071417_rp_drbike_new'"
    if source.count(old) != 1:
        raise ValueError('reviewed_runner_profile_required')
    return source.replace(old, new)


def forwarder(target, digest):
    if target != PRIVATE+'/shared/retail-runtime-push-'+digest+'.php' or re.fullmatch('[a-f0-9]{64}', digest) is None:
        raise ValueError('invalid_runner_target')
    return ("<?php\n// Retained cron entry: forward only to the approved snapshot runner.\n"
            "if (PHP_SAPI !== 'cli' || is_link('"+target+"') || hash_file('sha256', '"+target+"') !== '"+digest+"') { exit(3); }\n"
            "require '"+target+"';\n").encode()


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('action', choices=['preview', 'apply', 'verify', 'owner-preview', 'owner-apply', 'diagnose-owner', 'demo-preview', 'demo-apply'])
    p.add_argument('--release', type=Path, required=True)
    p.add_argument('--snapshot', type=Path, required=True)
    p.add_argument('--output', type=Path, required=True)
    p.add_argument('--plan-sha256')
    p.add_argument('--http-checks', action='store_true', help='Verify read endpoints with disposable authentication tokens')
    args = p.parse_args()
    if args.action in ['apply', 'owner-apply', 'demo-apply'] and re.fullmatch('[a-f0-9]{64}', args.plan_sha256 or '') is None:
        raise ValueError('reviewed_binding_plan_required')
    if args.http_checks and args.action != 'verify':
        raise ValueError('http_verification_scope_required')
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    validate_manifest(manifest)
    snapshot = json.loads(args.snapshot.read_text(encoding='utf-8'))
    if snapshot['source_sha256'] != '2b0efafe9de55384a7fbf0d1e01160b9ad77a406fe285197f973297b27aa48b3':
        raise ValueError('reviewed_snapshot_required')
    private = json.load(sys.stdin)
    if private.get('username') != 'u227071417' or private.get('database', {}).get('name') != 'u227071417_rp_drbike_new' \
            or private['database'].get('username') != 'u227071417_rp_drbike_new':
        raise ValueError('named_database_required')
    library, _, _ = operator_sources()
    source = Path(__file__).with_suffix('.php').read_bytes()
    owner_helper = Path(__file__).with_name('bound_owner.php').read_bytes()
    if not owner_helper.startswith(b'<?php') or source.count(b'// __OWNER_FUNCTIONS__') != 1:
        raise ValueError('owner_helper_scope_changed')
    source = source.replace(b'// __OWNER_FUNCTIONS__', owner_helper[5:])
    demo_helper = Path(__file__).with_name('bound_demo.php').read_bytes()
    if not demo_helper.startswith(b'<?php') or source.count(b'// __DEMO_FUNCTIONS__') != 1:
        raise ValueError('demo_helper_scope_changed')
    source = source.replace(b'// __DEMO_FUNCTIONS__', demo_helper[5:])
    runner = runner_source()
    runner_hash = hashlib.sha256(runner).hexdigest()
    runner_path = PRIVATE+'/shared/retail-runtime-push-'+runner_hash+'.php'
    shim = forwarder(runner_path, runner_hash)
    library_hash = hashlib.sha256(library).hexdigest()
    library_path = PRIVATE+'/shared/legacy-snapshot-'+library_hash+'.php'
    target = PRIVATE+'/shared/bind-drbike-'+hashlib.sha256(source).hexdigest()+'.php'
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=private['username'], password=private.pop('password'),
                       look_for_keys=False, allow_agent=False, timeout=25)
        with client.open_sftp() as sftp:
            if sftp.normalize(PRIVATE+'/shared') != PRIVATE+'/shared':
                raise ValueError('private_root_changed')
            for path, data in [(library_path, library), (target, source), (runner_path, runner)]:
                try:
                    with sftp.open(path, 'rb') as stream:
                        if stream.read() != data:
                            raise ValueError('private_operator_changed')
                except FileNotFoundError:
                    write_new(sftp, path, data, 0o600)
        payload = dict(action=args.action, release=manifest, snapshot=snapshot, database=private.pop('database'),
                       library=library_path, library_sha256=library_hash, media_sources=media_sources(manifest),
                       plan_sha256=args.plan_sha256, runner=runner_path, runner_sha256=runner_hash,
                       old_runner_sha256=OLD_RUNNER_HASH, forwarder=shim.decode(), forwarder_sha256=hashlib.sha256(shim).hexdigest(), http_checks=args.http_checks,
                       principal_email=private.pop('principal_email', None))
        for path in [target, library_path, runner_path]:
            _, out, err = client.exec_command('/opt/alt/php83/usr/bin/php -l '+shlex.quote(path), timeout=30)
            out.read(); err.read()
            if out.channel.recv_exit_status() != 0:
                raise ValueError('operator_syntax_failed')
        incoming, out, err = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 '+shlex.quote(target),
                                                timeout=600 if args.action == 'diagnose-owner' else 180)
        incoming.write(json.dumps(payload)); incoming.flush(); incoming.channel.shutdown_write()
        raw = out.read(); err.read(); code = out.channel.recv_exit_status()
        report = json.loads(raw)
        if code == 0 and args.action == 'verify':
            _, out, err = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 '+shlex.quote(runner_path)+' --dry-run', timeout=90)
            data = out.read(); err.read(); runner_code = out.channel.recv_exit_status()
            preflight = json.loads(data)
            report['push_runner_verified'] = runner_code == 0 and preflight.get('identity_verified') is True and preflight.get('mode') == 'dry-run'
            if not report['push_runner_verified']:
                code = 3
            with client.open_sftp() as sftp:
                with sftp.open(PRIVATE+'/shared/retail-runtime-push-health.json', 'rb') as stream:
                    health = json.load(stream)
            finished = datetime.fromisoformat(health['finished_at'].replace('Z', '+00:00'))
            report['push_cron_health'] = dict(identity_verified=health.get('identity_verified') is True,
                                             mode=health.get('mode'), finished_at=health['finished_at'],
                                             recent=(datetime.now(timezone.utc)-finished).total_seconds() < 180)
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8')
        print(json.dumps(report))
        if code != 0:
            raise SystemExit(code)
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps(dict(error='snapshot_binding_unavailable', type=type(error).__name__)))
        sys.exit(3)
