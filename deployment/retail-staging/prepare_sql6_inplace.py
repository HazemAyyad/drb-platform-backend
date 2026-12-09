"""Build a pinned INSERT-only payload for the unchanged SQL6 business schema."""
import argparse
import gzip
import hashlib
import json
from pathlib import Path
import re
from snapshot_sql import statements, identifier

SOURCE = 'a5eb4e6eb87062f162660da01ef3e0a3b07c3df25248823ab76e27d6736a3bdf'
PREVIOUS = '027a66ae9f9e810f55fd0304f132a2b41606199e9bdb596c77c8c43166b4f07b'
PROTECTED = re.compile(r'^(?:security_access_visitors$|online_store_|social_|notification_|admin_notification|admin_device_tokens$|employee_notification|support_|app_settings$|users$|personal_access_tokens$|sessions$|jobs$|failed_jobs$|migrations$|password_reset)')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--directory', type=Path, required=True)
    parser.add_argument('--previous-manifest', type=Path, required=True)
    args = parser.parse_args()
    root = args.directory
    manifest = json.loads((root/'source-manifest.json').read_text(encoding='utf-8'))
    previous = json.loads(args.previous_manifest.read_text(encoding='utf-8'))
    if manifest.get('source_sha256') != SOURCE or previous.get('source_sha256') != PREVIOUS:
        raise ValueError('sql6_pinned_sources_required')
    if set(manifest['tables']) != set(previous['tables']) or any(spec['columns'] != previous['tables'][name]['columns'] for name,spec in manifest['tables'].items()):
        raise ValueError('sql6_same_schema_required')
    archive = root/'validated.sql.gz'
    if archive.is_symlink() or hashlib.file_digest(archive.open('rb'),'sha256').hexdigest() != manifest['gzip_sha256']:
        raise ValueError('sql6_validated_archive_changed')
    selected = {name:spec for name,spec in manifest['tables'].items() if not PROTECTED.match(name)}
    output = root/'core-data-safe.sql.gz'; digest = hashlib.sha256(); size = 0; inserted = {}; statement_count = 0
    with gzip.open(archive,'rb') as stream:
        raw = stream.read()
    if hashlib.sha256(raw).hexdigest() != manifest['canonical_sha256']:
        raise ValueError('sql6_canonical_changed')
    with output.open('xb') as destination, gzip.GzipFile(filename='',fileobj=destination,mode='wb',mtime=0) as stream:
        for tokens in statements(raw.decode('utf-8')):
            if [value.upper() for _,value in tokens[:2]] != ['INSERT','INTO']:
                continue
            table = identifier(tokens[2][1])
            if table not in selected:
                continue
            end = next(index for index,(_,value) in enumerate(tokens[4:],4) if value == ')')
            rename = {'maintenance':{'reciept_time':'receipt_time'},'pictures':{'img':'file'}}.get(table,{})
            for index in range(4,end):
                kind,value = tokens[index]
                if kind == 'ident' and identifier(value) in rename:
                    tokens[index] = (kind,'`'+rename[identifier(value)]+'`')
            data = (' '.join(value for _,value in tokens)+';\n').encode('utf-8')
            digest.update(data); size += len(data); stream.write(data)
            statement_count += 1; inserted[table] = inserted.get(table,0)+1
    plan = dict(purpose='sql6_same_database_core_data',database='u227071417_rp_drbike_next',source_sha256=SOURCE,
        previous_sha256=PREVIOUS,data_sha256=digest.hexdigest(),data_bytes=size,gzip_sha256=hashlib.file_digest(output.open('rb'),'sha256').hexdigest(),
        gzip_bytes=output.stat().st_size,insert_statements=statement_count,tables=selected,
        protected_tables=sorted(set(manifest['tables'])-set(selected)),
        column_renames={'maintenance':{'reciept_time':'receipt_time'},'pictures':{'img':'file'}},
        execution='Not executed. Require guarded backup, review, transaction, media reconciliation and verification before commit.')
    (root/'core-data-safe-plan.json').write_text(json.dumps(plan,indent=2),encoding='utf-8')
    print(json.dumps(dict(prepared=True,database_writes=False,tables=len(selected),rows=sum(s['rows'] for s in selected.values()),gzip_bytes=plan['gzip_bytes'])))


if __name__ == '__main__':
    main()
