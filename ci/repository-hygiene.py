"""Check the working tree without printing secret values or reading Git history."""
import pathlib, re, subprocess, sys
root = pathlib.Path(__file__).resolve().parents[1]
names = subprocess.check_output(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], cwd=root).decode().split('\0')
bad=[]
for name in sorted(set(names)):
    p=root/name
    if not p.is_file():
        continue
    n=name.lower()
    parts=n.split('/')
    forbidden = (n.endswith(('.sql','.sql.gz','.sql.zip','.dump','.bak','.jks','.keystore','.p12','.pfx','.pem'))
        or any(x in parts for x in ('vendor','node_modules','build','uploads','backups'))
        or (p.name.startswith('.env') and p.name != '.env.example')
        or ('adminsdk' in n and n.endswith('.json')))
    if forbidden:
        bad.append((name, 'private/generated/data file'))
        continue
    if p.stat().st_size > 4_000_000:
        continue
    data=p.read_bytes()
    if b'\0' in data:
        continue
    text=data.decode('utf-8',errors='replace')
    # Match key material rather than instructional references to key headers.
    if re.search(r'-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----\s*(?:\\n|\s)[A-Za-z0-9+/=]{32,}', text):
        bad.append((name, 'private key material'))
    if re.search(r'\b(?:AKIA|ASIA)[A-Z0-9]{16}\b', text):
        bad.append((name, 'AWS access identifier'))
    if re.search(r'\bgh[pousr]_[A-Za-z0-9]{36,}\b', text):
        bad.append((name, 'GitHub token'))
    if p.name == '.env.example':
        for line in text.splitlines():
            if '=' not in line or line.lstrip().startswith('#'):
                continue
            key,value=line.split('=',1)
            value=value.strip(' "\'')
            if re.search(r'(PASSWORD|SECRET|TOKEN|CREDENTIALS|API_KEY|APP_KEY)$',key) and value not in ('','null','false') and not re.fullmatch(r'\$\{[A-Z_]+\}', value):
                bad.append((name, 'nonempty sensitive example setting: '+key))
for name,kind in bad:
    print(name+': '+kind)
print(f'Repository hygiene: {len(bad)} finding(s). Pattern check; historical objects are outside this check.')
sys.exit(bool(bad))
