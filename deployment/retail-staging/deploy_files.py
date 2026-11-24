"""Upload code only to the explicitly assigned new Hostinger staging paths.

SSH credentials arrive through stdin, never arguments/files/logs. This script
does not read application env files or connect to any database. Activation is a
separate operation after new database identities and migrations are verified.
"""
import argparse
import hashlib
import json
import posixpath
import re
import shlex
import sys
import tarfile
import uuid
from datetime import datetime, timezone
from pathlib import Path

PUBLIC = '/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'
PRIVATE = '/home/u227071417/retail-platform-staging'
DOMAIN = 'retail-platform.dr-bike.shop'
TEMPLATE_ROOT = Path(__file__).resolve().parent


def validate_archive(path):
    allowed = {'app', 'bootstrap', 'config', 'database', 'resources', 'routes', 'public',
               'artisan', 'composer.json', 'composer.lock'}
    with tarfile.open(path, 'r:gz') as bundle:
        seen = set()
        for member in bundle.getmembers():
            parts = member.name.rstrip('/').split('/')
            if (member.name.startswith('/') or '..' in parts or '' in parts
                    or parts[0] not in allowed or member.issym() or member.islnk()
                    or not (member.isdir() or member.isfile()) or member.name in seen
                    or Path(member.name).name.startswith('.env')
                    or member.name.lower().endswith(('.sql', '.sqlite', '.db', '.key', '.pem'))):
                raise ValueError('Unsafe source archive')
            seen.add(member.name)
        if not {'artisan', 'composer.json', 'composer.lock', 'public/index.php'}.issubset(seen):
            raise ValueError('Missing application source')
    return hashlib.sha256(path.read_bytes()).hexdigest()


def remote(client, command):
    incoming, output, _ = client.exec_command(command, timeout=900)
    incoming.close()
    output.channel.set_combine_stderr(True)
    for line in output:
        print(line, end='', flush=True)
    code = output.channel.recv_exit_status()
    if code:
        raise RuntimeError('Staging command failed with exit '+str(code))


def write_new(sftp, path, data, mode):
    # O_EXCL: even a stale prior attempt is never silently overwritten.
    with sftp.open(path, 'wx') as stream:
        stream.write(data)
    sftp.chmod(path, mode)


def exists(sftp, path):
    try:
        sftp.lstat(path)
        return True
    except FileNotFoundError:
        return False


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archive', type=Path)
    parser.add_argument('--revision', required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--previous', type=Path, help='Replace only an inactive gate from this exact prior release manifest')
    args = parser.parse_args()
    if not re.fullmatch('[0-9a-f]{40}', args.revision):
        parser.error('A full source commit is required')
    digest = validate_archive(args.archive)
    previous = json.loads(args.previous.read_text(encoding='utf-8')) if args.previous else None
    if previous and (previous.get('domain') != DOMAIN or previous.get('public_root') != PUBLIC
                     or not re.fullmatch('[0-9a-f]{64}', previous.get('front_sha256', ''))):
        raise ValueError('Unexpected previous staging scope')
    identity = json.load(sys.stdin)
    if identity['username'] != 'u227071417':
        raise ValueError('Unexpected hosting account')
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    client.connect('147.93.54.40', port=65002, username=identity['username'],
                   password=identity.pop('password'), look_for_keys=False, allow_agent=False,
                   timeout=25, banner_timeout=45, auth_timeout=30)
    client.get_transport().set_keepalive(30)
    release_id = datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'-'+args.revision[:12]+'-'+uuid.uuid4().hex[:8]
    release = posixpath.join(PRIVATE, 'releases', release_id)
    archive = posixpath.join(PRIVATE, 'incoming', release_id+'.tar.gz')
    try:
        with client.open_sftp() as sftp:
            if sftp.normalize(PUBLIC) != PUBLIC:
                raise RuntimeError('Public document root resolves somewhere else')
            # Inspect names only; do not open or alter the default Hostinger page.
            allowed_public = {'default.php', 'index.php', '.htaccess'} if previous else {'default.php'}
            if set(sftp.listdir(PUBLIC)) - allowed_public:
                raise RuntimeError('Public root is not a new empty Hostinger site')
            if previous:
                if exists(sftp, PRIVATE+'/shared/active-release.json'):
                    raise RuntimeError('Code replacement requires the staging application to remain inactive')
                with sftp.open(PUBLIC+'/index.php') as stream:
                    old_front = stream.read()
                with sftp.open(PUBLIC+'/.htaccess') as stream:
                    old_rules = stream.read()
                if (hashlib.sha256(old_front).hexdigest() != previous['front_sha256']
                        or old_rules != (TEMPLATE_ROOT/'public.htaccess').read_bytes()):
                    raise RuntimeError('Existing public files do not match this staging deployment')
            if exists(sftp, PRIVATE):
                if sftp.normalize(PRIVATE) != PRIVATE:
                    raise RuntimeError('Private root must not be a symlink')
                marker = PRIVATE+'/scope.json'
                if not exists(sftp, marker):
                    raise RuntimeError('Unclaimed private root; refusing existing contents')
                with sftp.open(marker) as stream:
                    saved = json.load(stream)
                if saved != {'schema': 1, 'domain': DOMAIN, 'public_root': PUBLIC}:
                    raise RuntimeError('Private root identity mismatch')
            else:
                sftp.mkdir(PRIVATE, mode=0o700)
                write_new(sftp, PRIVATE+'/scope.json', json.dumps({'schema': 1, 'domain': DOMAIN, 'public_root': PUBLIC}).encode(), 0o600)
            for name in ['releases', 'incoming', 'shared', 'tmp', 'cache', 'cache/composer', 'cache/composer-home']:
                path = PRIVATE+'/'+name
                if not exists(sftp, path):
                    sftp.mkdir(path, mode=0o700)
                elif sftp.normalize(path) != path:
                    raise RuntimeError('Unexpected private directory link')
            sftp.mkdir(release, mode=0o700)
            with args.archive.open('rb') as source, sftp.open(archive, 'wx') as target:
                while chunk := source.read(1024*1024):
                    target.write(chunk)
            sftp.chmod(archive, 0o600)
        q = shlex.quote
        remote(client, 'set -eu\numask 077\n'
               +'test "$(sha256sum '+q(archive)+' | cut -d " " -f 1)" = '+q(digest)+'\n'
               +'tar --no-same-owner --no-same-permissions --keep-old-files -xzf '+q(archive)+' -C '+q(release)+'\n'
               +'cd '+q(release)+'\n'
               +'mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache\n'
               +'export COMPOSER_CACHE_DIR='+q(PRIVATE+'/cache/composer')+'\n'
               +'export COMPOSER_HOME='+q(PRIVATE+'/cache/composer-home')+'\n'
               +'export TMPDIR='+q(PRIVATE+'/tmp')+'\n'
               +'/opt/alt/php83/usr/bin/php /usr/local/bin/composer install --no-dev --no-scripts --no-plugins --no-interaction --prefer-dist --optimize-autoloader\n'
               +'/opt/alt/php83/usr/bin/php /usr/local/bin/composer check-platform-reqs --no-dev --no-plugins\n'
               +'/opt/alt/php83/usr/bin/php -r '+q('require "vendor/autoload.php"; echo "New release autoload ready; application not booted.\\n";')+'\n')
        front = (TEMPLATE_ROOT/'index.php').read_text(encoding='utf-8').replace('__PRIVATE_ROOT__', PRIVATE).replace('__RELEASE_PATH__', release).replace('__SOURCE_REVISION__', args.revision)
        result = {'domain': DOMAIN, 'public_root': PUBLIC, 'private_release': release,
                  'source_revision': args.revision, 'source_archive_sha256': digest,
                  'framework_booted': False, 'database_operations': False,
                  'front_sha256': hashlib.sha256(front.encode()).hexdigest()}
        with client.open_sftp() as sftp:
            write_new(sftp, release+'/staging-release.json', json.dumps(result, indent=2).encode(), 0o600)
            if previous:
                # Recheck immediately before the atomic replacement. Preserve the
                # old owned gate privately; never overwrite default.php or data.
                with sftp.open(PUBLIC+'/index.php') as stream:
                    if stream.read() != old_front:
                        raise RuntimeError('Gate changed during upload')
                if exists(sftp, PRIVATE+'/shared/active-release.json'):
                    raise RuntimeError('Activation changed during upload')
                write_new(sftp, PRIVATE+'/shared/previous-front-'+release_id+'.php', old_front, 0o600)
                next_front = PRIVATE+'/shared/next-front-'+release_id+'.php'
                write_new(sftp, next_front, front.encode(), 0o644)
                sftp.posix_rename(next_front, PUBLIC+'/index.php')
            else:
                write_new(sftp, PUBLIC+'/index.php', front.encode(), 0o644)
                write_new(sftp, PUBLIC+'/.htaccess', (TEMPLATE_ROOT/'public.htaccess').read_bytes(), 0o644)
        args.output.write_text(json.dumps(result, indent=2), encoding='utf-8')
        print(json.dumps(result, indent=2))
    finally:
        client.close()


if __name__ == '__main__':
    main()
