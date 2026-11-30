"""Protect the staging backup key with the current Windows account, outside Git.

Secrets travel through child-process stdin/stdout only, never arguments or logs.
"""
import base64
import hashlib
import os
from pathlib import Path
import subprocess

KEY_FILE = Path.home()/'.ssh/retail-platform-staging-backup-key.dpapi'


def _powershell(script, value):
    if os.name != 'nt':
        raise ValueError('windows_key_protection_required')
    completed = subprocess.run(['pwsh', '-NoLogo', '-NoProfile', '-NonInteractive', '-Command', "$ErrorActionPreference='Stop'; "+script],
                               input=value, capture_output=True, encoding='utf-8', creationflags=subprocess.CREATE_NO_WINDOW)
    if completed.returncode != 0:
        raise ValueError('backup_key_protection_failed')
    return completed.stdout.strip()


def validate(value):
    try:
        raw = base64.b64decode(value, validate=True)
    except (ValueError, TypeError):
        raise ValueError('invalid_backup_key') from None
    if len(raw) != 32:
        raise ValueError('invalid_backup_key')
    return hashlib.sha256(raw).hexdigest()


def load(path=KEY_FILE):
    if path.is_symlink() or not path.is_file():
        raise ValueError('protected_backup_key_required')
    value = _powershell("$secure=ConvertTo-SecureString -String ([Console]::In.ReadToEnd().Trim()); "
                        "$pointer=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure); "
                        "try { [Console]::Out.Write([Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)) } "
                        "finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }", path.read_text(encoding='utf-8'))
    validate(value)
    return value


def protect(value, path=KEY_FILE):
    digest = validate(value)
    if path.exists() or path.is_symlink():
        if validate(load(path)) != digest:
            raise ValueError('protected_backup_key_mismatch')
        return digest
    if not path.parent.is_dir() or path.parent.is_symlink():
        raise ValueError('private_backup_key_directory_required')
    encrypted = _powershell("$secure=ConvertTo-SecureString -String ([Console]::In.ReadToEnd()) -AsPlainText -Force; "
                            "[Console]::Out.Write((ConvertFrom-SecureString -SecureString $secure))", value)
    with path.open('x', encoding='utf-8') as stream:
        stream.write(encrypted)
    if validate(load(path)) != digest:
        raise ValueError('protected_backup_key_verification_failed')
    return digest
