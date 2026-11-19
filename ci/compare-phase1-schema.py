"""Compare structural metadata only. Does not connect to a DB or load SQL."""
import json, re, sys
from pathlib import Path

root=Path(__file__).resolve().parents[1]
reference=json.loads((root/'architecture/reference/production-schema-20261118.json').read_text(encoding='utf-8'))
fresh=json.loads((root/'.phase1/schema-audit.json').read_text(encoding='utf-8'))
expected=reference['tables']
actual={row['name']:{} for row in fresh['tables']}
for row in fresh['columns']:
    actual[row['table_name']][row['name']]={'type':row['type'],'nullable':row['nullable']=='YES'}
def normalized(value):
    return re.sub(r'\b(tinyint|smallint|mediumint|int|bigint)\(\d+\)',r'\1',value.lower())
missing_columns={}
extra_columns={}
differences=[]
for table in sorted(set(expected)&set(actual)):
    missing=set(expected[table])-set(actual[table])
    extra=set(actual[table])-set(expected[table])
    if missing: missing_columns[table]=sorted(missing)
    if extra: extra_columns[table]=sorted(extra)
    for column in sorted(set(expected[table])&set(actual[table])):
        before=expected[table][column]
        after=actual[table][column]
        if normalized(before['type'])!=normalized(after['type']) or before['nullable']!=after['nullable']:
            differences.append({'table':table,'column':column,'reference':before,'fresh':after})
report={'reference_table_count':len(expected),'fresh_table_count':len(actual),
 'migrations_applied':fresh['migration_count'],'missing_tables':sorted(set(expected)-set(actual)),
 'extra_tables':sorted(set(actual)-set(expected)), 'missing_columns':missing_columns,
 'extra_columns':extra_columns,'type_or_nullability_differences':differences,
 'scope':'Columns/types/nullability only. Defaults, indexes, FKs and data are not asserted equivalent. Integer display widths are normalized; MariaDB longtext vs MySQL JSON is reported.'}
(root/'architecture/PHASE1_SCHEMA_COMPARISON.json').write_text(json.dumps(report,indent=2,ensure_ascii=False)+'\n',encoding='utf-8')
print(json.dumps({key:report[key] for key in ['reference_table_count','fresh_table_count','migrations_applied','missing_tables','extra_tables']},ensure_ascii=False))
print(json.dumps({'tables_with_missing_columns':len(missing_columns),'missing_column_count':sum(map(len,missing_columns.values())),
 'tables_with_extra_columns':len(extra_columns),'extra_column_count':sum(map(len,extra_columns.values())),
 'type_or_nullability_differences':len(differences)}))
sys.exit(bool(report['missing_tables'] or missing_columns))
