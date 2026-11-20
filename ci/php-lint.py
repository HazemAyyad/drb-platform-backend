"""Lint maintained PHP source without booting Laravel."""
import os, pathlib, subprocess, sys
root=pathlib.Path(__file__).resolve().parents[1]
paths=[]
for folder in ('app','bootstrap','config','database','routes','tests','ci'):
    paths.extend(sorted((root/folder).rglob('*.php')))
paths.append(root/'artisan')
failures=[]
for start in range(0,len(paths),40):
    batch=paths[start:start+40]
    result=subprocess.run([os.environ.get('PHP_BINARY','php'),'-l',*[str(path) for path in batch]],capture_output=True,text=True)
    if result.returncode:
        failures.extend(str(path.relative_to(root)) for path in batch)
        print(result.stdout+result.stderr)
print(f'PHP lint: {len(paths)} files; {len(failures)} files in failed batches.')
sys.exit(bool(failures))
