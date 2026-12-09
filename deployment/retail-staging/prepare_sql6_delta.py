"""Compute literal row deltas between two validated dumps, without a database."""
import argparse
import gzip
import hashlib
import json
from pathlib import Path
from snapshot_sql import statements, identifier
from prepare_sql5_inplace import PROTECTED

SOURCE = 'a5eb4e6eb87062f162660da01ef3e0a3b07c3df25248823ab76e27d6736a3bdf'
PREVIOUS = '027a66ae9f9e810f55fd0304f132a2b41606199e9bdb596c77c8c43166b4f07b'
USER_KEEP = {'fcm_token', 'remember_token', 'last_seen_at', 'updated_at'}


def rows_from_tokens(tokens, columns):
    end = next(i for i, (_,v) in enumerate(tokens[4:],4) if v == ')')
    if [identifier(v) for k,v in tokens[4:end] if k == 'ident'] != columns:
        raise ValueError('delta_column_order_changed')
    cursor = end+2
    while cursor < len(tokens):
        if tokens[cursor][1] != '(': raise ValueError('delta_row_required')
        cursor += 1; row = []
        for index in range(len(columns)):
            kind,value = tokens[cursor]; cursor += 1
            if value in ['-','+']:
                kind,number = tokens[cursor]; cursor += 1
                if kind != 'number': raise ValueError('delta_numeric_required')
                value += number
            elif kind not in ['string','number'] and not (kind == 'word' and value.upper() == 'NULL'):
                raise ValueError('delta_literal_required')
            row.append(value)
            if tokens[cursor][1] != (',' if index < len(columns)-1 else ')'):
                raise ValueError('delta_row_width_changed')
            cursor += 1
        yield row
        if cursor < len(tokens):
            if tokens[cursor][1] != ',': raise ValueError('delta_row_separator_required')
            cursor += 1


def load_rows(directory, manifest, selected):
    archive = directory/'validated.sql.gz'
    if archive.is_symlink() or hashlib.file_digest(archive.open('rb'),'sha256').hexdigest() != manifest['gzip_sha256']:
        raise ValueError('delta_archive_changed')
    with gzip.open(archive,'rb') as stream: raw = stream.read()
    if hashlib.sha256(raw).hexdigest() != manifest['canonical_sha256']: raise ValueError('delta_canonical_changed')
    result = {name:{} for name in selected}
    for tokens in statements(raw.decode('utf-8')):
        if [v.upper() for _,v in tokens[:2]] != ['INSERT','INTO']: continue
        table = identifier(tokens[2][1])
        if table not in selected: continue
        columns = manifest['tables'][table]['columns']
        for row in rows_from_tokens(tokens,columns):
            key = row[columns.index('id')]
            if key in result[table]: raise ValueError('duplicate_delta_row_id')
            result[table][key] = row
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--directory',type=Path,required=True)
    parser.add_argument('--previous-directory',type=Path,required=True)
    args = parser.parse_args()
    before = json.loads((args.previous_directory/'source-manifest.json').read_text(encoding='utf-8'))
    after = json.loads((args.directory/'source-manifest.json').read_text(encoding='utf-8'))
    if before['source_sha256'] != PREVIOUS or after['source_sha256'] != SOURCE: raise ValueError('pinned_delta_sources_required')
    if set(before['tables']) != set(after['tables']) or any(before['tables'][t]['columns'] != s['columns'] for t,s in after['tables'].items()):
        raise ValueError('delta_schema_requires_review')
    selected = [t for t,s in after['tables'].items() if (not PROTECTED.match(t) or t == 'users') and 'id' in s['columns']]
    excluded = [t for t,s in after['tables'].items() if not PROTECTED.match(t) and 'id' not in s['columns'] and s != before['tables'][t]]
    if excluded: raise ValueError('changed_composite_key_table_requires_review')
    old = load_rows(args.previous_directory,before,selected)
    new = load_rows(args.directory,after,selected)
    operations = []; counts = {}
    for table in selected:
        columns = after['tables'][table]['columns']
        rename = {'maintenance':{'reciept_time':'receipt_time'},'pictures':{'img':'file'}}.get(table,{})
        columns = [rename.get(c,c) for c in columns]
        for key in sorted(old[table].keys() | new[table].keys()):
            left = old[table].get(key); right = new[table].get(key)
            if left == right: continue
            changes = [c for i,c in enumerate(columns) if left is None or right is None or left[i] != right[i]]
            if table == 'users': changes = [c for c in changes if c not in USER_KEEP]
            if not changes: continue
            operation = dict(table=table,id=key,columns=columns,before=left,after=right,changed=changes)
            operations.append(operation)
            stats = counts.setdefault(table,dict(insert=0,update=0,delete=0))
            stats['insert' if left is None else 'delete' if right is None else 'update'] += 1
    payload = dict(purpose='reviewed_sql6_row_delta',source_sha256=SOURCE,previous_sha256=PREVIOUS,
                   database='u227071417_rp_drbike_next',operations=operations,counts=counts)
    raw = json.dumps(payload,separators=(',',':')).encode()
    target = args.directory/'row-delta.json.gz'
    with target.open('xb') as file, gzip.GzipFile(filename='',fileobj=file,mode='wb',mtime=0) as stream: stream.write(raw)
    receipt = dict(source_sha256=SOURCE,previous_sha256=PREVIOUS,payload_sha256=hashlib.sha256(raw).hexdigest(),
                   gzip_sha256=hashlib.file_digest(target.open('rb'),'sha256').hexdigest(),gzip_bytes=target.stat().st_size,operations=len(operations),counts=counts)
    (args.directory/'row-delta-plan.json').write_text(json.dumps(receipt,indent=2),encoding='utf-8')
    print(json.dumps(dict(prepared=True,database_writes=False,**receipt)))


if __name__ == '__main__': main()
