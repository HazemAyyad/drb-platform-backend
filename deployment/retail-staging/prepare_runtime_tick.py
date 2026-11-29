"""Upload and preflight the private staging FCM runner; never install a cron job."""
import argparse
import hashlib
import json
from pathlib import Path
import shlex
import subprocess
import sys

from deploy_files import DOMAIN, PRIVATE, PUBLIC, write_new
from deploy_runtime import ROOT, expected_hash, validate_manifest


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--apply', action='store_true')
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    release = validate_manifest(manifest)
    source_path = Path(__file__).with_name('runtime_tick.php')
    relative = source_path.relative_to(ROOT).as_posix()
    if subprocess.check_output(['git', 'status', '--porcelain', '--', relative], cwd=ROOT):
        raise ValueError('committed_runner_source_required')
    source = subprocess.check_output(['git', 'show', 'HEAD:'+relative], cwd=ROOT)
    if source_path.read_bytes().replace(b'\r\n', b'\n') != source:
        raise ValueError('runner_source_changed')
    dependency = 'app/Tenancy/Runtime/BusinessPushOutbox.php'
    needed = subprocess.check_output(['git', 'show', 'HEAD:'+dependency], cwd=ROOT)
    if expected_hash(manifest, dependency) != hashlib.sha256(needed).hexdigest():
        raise ValueError('deploy_bounded_outbox_first')
    digest = hashlib.sha256(source).hexdigest()
    target = PRIVATE+'/shared/retail-runtime-push-'+digest+'.php'
    report = dict(domain=DOMAIN, runner=target, sha256=digest, cron_installed=False,
                  command='/opt/alt/php83/usr/bin/php '+shlex.quote(target)+' --run',
                  health_file=PRIVATE+'/shared/retail-runtime-push-health.json')
    if not args.apply:
        print(json.dumps(dict(report, preview=True, server_writes=False)))
        return
    identity = json.load(sys.stdin)
    if identity['username'] != 'u227071417':
        raise ValueError('unexpected_host_account')
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'], password=identity.pop('password'),
                       look_for_keys=False, allow_agent=False, timeout=25)
        with client.open_sftp() as sftp:
            if sftp.normalize(PRIVATE+'/shared') != PRIVATE+'/shared':
                raise ValueError('linked_private_root')
            with sftp.open(PRIVATE+'/scope.json', 'rb') as stream:
                if json.load(stream) != dict(schema=1, domain=DOMAIN, public_root=PUBLIC):
                    raise ValueError('scope_mismatch')
            with sftp.open(release+'/staging-release.json', 'rb') as stream:
                if json.load(stream) != manifest:
                    raise ValueError('manifest_changed')
            try:
                with sftp.open(target, 'rb') as stream:
                    if stream.read() != source:
                        raise ValueError('runner_changed')
            except FileNotFoundError:
                write_new(sftp, target, source, 0o600)
        incoming, output, _ = client.exec_command('/opt/alt/php83/usr/bin/php -l '+shlex.quote(target), timeout=30)
        output.read()
        if output.channel.recv_exit_status() != 0:
            raise ValueError('runner_syntax_failed')
        incoming, output, _ = client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 '+shlex.quote(target)+' --dry-run', timeout=90)
        raw = output.read()
        if output.channel.recv_exit_status() != 0:
            raise ValueError('runner_preflight_failed')
        preflight = json.loads(raw)
        if preflight.get('domain') != DOMAIN or preflight.get('mode') != 'dry-run' or preflight.get('identity_verified') is not True:
            raise ValueError('runner_preflight_scope')
        report.update(preflight=preflight, enabled=False)
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8')
        print(json.dumps(report))
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps(dict(error='runtime_runner_preparation_failed', type=type(error).__name__)))
        sys.exit(3)
