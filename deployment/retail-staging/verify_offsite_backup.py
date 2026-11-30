"""Verify quarantine ciphertext and all ZIP entries on F, without any DB use."""
import argparse
import json
import os
from pathlib import Path
import subprocess
import shutil
import uuid

import private_backup_key


ROOT = Path('F:/retail-platform-build-cache/tenant-backups')
KEY_SHA256 = '9059e3cc107955bc99337f7176641b1dabd90988ac60b9b9e84c8881cf2028c3'


def private_workspace():
    path = ROOT/('.verify-'+uuid.uuid4().hex)
    if os.name != 'nt' or ROOT.is_symlink() or ROOT.resolve() != ROOT:
        raise ValueError('private_windows_backup_root_required')
    # Create empty, then replace inherited ACLs BEFORE decrypting any bytes.
    path.mkdir()
    private_backup_key._powershell(
        "$p=ConvertFrom-Json ([Console]::In.ReadToEnd()); "
        "$acl=[System.Security.AccessControl.DirectorySecurity]::new(); "
        "$acl.SetAccessRuleProtection($true,$false); "
        "$sid=[System.Security.Principal.WindowsIdentity]::GetCurrent().User; "
        "$rule=[System.Security.AccessControl.FileSystemAccessRule]::new($sid,'FullControl','ContainerInherit,ObjectInherit','None','Allow'); "
        "$acl.SetOwner($sid);$acl.AddAccessRule($rule);Set-Acl -LiteralPath $p -AclObject $acl; "
        "if(-not (Get-Acl -LiteralPath $p).AreAccessRulesProtected){throw 'private_acl_required'}",
        json.dumps(str(path)))
    return path


def verify(artifact, report):
    if artifact.parent != ROOT or artifact.is_symlink() or not artifact.is_file():
        raise ValueError('offsite_artifact_required')
    key = private_backup_key.load()
    if private_backup_key.validate(key) != KEY_SHA256:
        raise ValueError('protected_backup_key_mismatch')
    workspace = private_workspace()
    payload = dict(artifact=artifact.as_posix(), workspace=workspace.as_posix(), key=key,
                   key_sha256=KEY_SHA256, artifact_sha256=report['artifact_sha256'], artifact_bytes=report['artifact_bytes'])
    if 'archive_sha256' in report:
        payload.update(archive_sha256=report['archive_sha256'],archive_bytes=report['archive_bytes'])
    php = os.environ.get('RETAIL_PHP_BINARY', 'C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe')
    try:
        # RTPB1 only adds framing/authentication bytes to the ZIP; it cannot
        # make its plaintext ZIP larger than the ciphertext file.
        if type(report['artifact_bytes']) is not int or not 0<report['artifact_bytes']<=11*1024**3:
            raise ValueError('offsite_artifact_size_invalid')
        if shutil.disk_usage(workspace).free < report['artifact_bytes']+1024**3:
            raise ValueError('offsite_verification_disk_space_required')
        result = subprocess.run([php, '-d', 'extension=zip', str(Path(__file__).with_suffix('.php'))],
                                input=json.dumps(payload), capture_output=True, encoding='utf-8', timeout=7200,
                                creationflags=subprocess.CREATE_NO_WINDOW)
        if result.returncode != 0:
            raise ValueError('offsite_backup_verification_failed')
        return json.loads(result.stdout)
    finally:
        # Never recursively delete: PHP removes its one private plaintext ZIP.
        if workspace.exists() and not any(workspace.iterdir()):
            workspace.rmdir()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--artifact', type=Path, required=True)
    parser.add_argument('--receipt', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    verified = verify(args.artifact, json.loads(args.receipt.read_text(encoding='utf-8')))
    args.output.write_text(json.dumps(verified, indent=2)+'\n', encoding='utf-8')
    print(json.dumps(verified))


if __name__ == '__main__':
    main()
