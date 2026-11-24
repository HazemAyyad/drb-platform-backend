"""Publish only the two verified preview APK certificates to this staging domain."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys

from deploy_files import DOMAIN, PRIVATE, PUBLIC, write_new, exists

EXPECTED = {'11111111-1111-4111-8111-111111111111': 'com.retailplatform.preview.storea',
            '33333333-3333-4333-8333-333333333333': 'com.retailplatform.preview.altamayoz'}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--manifests', type=Path, nargs=2, required=True)
    parser.add_argument('--apksigner', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    apps = []
    seen = set()
    for path in args.manifests:
        metadata = json.loads(path.read_text(encoding='utf-8'))
        store = metadata['store_id']
        if (store not in EXPECTED or store in seen or metadata['android_id'] != EXPECTED[store]
                or metadata['environment'] != 'https://'+DOMAIN+'/' or metadata['source_dirty']
                or not metadata['native_identity_verified'] or metadata['build'] != 2
                or Path(metadata['artifact']).name != metadata['artifact']):
            raise ValueError('Unexpected APK identity')
        apk = path.parent/metadata['artifact']
        if hashlib.sha256(apk.read_bytes()).hexdigest() != metadata['sha256']:
            raise ValueError('APK checksum mismatch')
        verified = subprocess.run([str(args.apksigner), 'verify', '--print-certs', str(apk)],
                                  capture_output=True, text=True, check=True)
        fingerprints = re.findall(r'^Signer #\d+ certificate SHA-256 digest: ([a-fA-F0-9]{64})$', verified.stdout, re.MULTILINE)
        if len(fingerprints) != 1:
            raise ValueError('Exactly one verified APK signer is required')
        digest = fingerprints[0].upper()
        apps.append({'store_id': store, 'android_id': EXPECTED[store],
                     'sha256_cert_fingerprints': [':'.join(digest[i:i+2] for i in range(0, 64, 2))]})
        seen.add(store)
    document = {'schema': 1, 'domain': DOMAIN, 'applications': apps}
    content = json.dumps(document, indent=2).encode()
    identity = json.load(sys.stdin)
    if identity['username'] != 'u227071417':
        raise ValueError('Unexpected hosting account')
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'], password=identity.pop('password'),
                       look_for_keys=False, allow_agent=False, timeout=25, banner_timeout=45, auth_timeout=30)
        with client.open_sftp() as sftp:
            if sftp.normalize(PRIVATE+'/shared') != PRIVATE+'/shared':
                raise ValueError('Unexpected private path')
            with sftp.open(PRIVATE+'/scope.json') as stream:
                if json.load(stream) != {'schema': 1, 'domain': DOMAIN, 'public_root': PUBLIC}:
                    raise ValueError('Private scope mismatch')
            target = PRIVATE+'/shared/android-app-links.json'
            if exists(sftp, target):
                with sftp.open(target) as stream:
                    if stream.read() != content:
                        raise ValueError('Existing associations require explicit reviewed replacement')
            else:
                write_new(sftp, target, content, 0o600)
        args.output.write_bytes(content)
        print(json.dumps({'domain': DOMAIN, 'preview_associations_prepared': 2,
                          'sha256': hashlib.sha256(content).hexdigest(), 'device_verification': False}))
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps({'error': 'app_links_setup_failed', 'type': type(error).__name__}))
        sys.exit(3)
