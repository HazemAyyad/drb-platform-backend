"""Validate phpMyAdmin table snapshots without executing SQL or exposing row data.

Only base-table DDL and INSERT ... VALUES literals survive. Session statements
are replaced by fixed settings. Database selectors, executable SQL comments,
programs, files, account commands and cross-database identifiers are rejected.
"""
import argparse
import collections
from decimal import Decimal, localcontext
import gzip
import hashlib
import json
from pathlib import Path
import re

TOKEN = re.compile(r"(?P<space>\s+)|(?P<comment>--(?=\s)[^\r\n]*|\#[^\r\n]*|/\*[\s\S]*?\*/)"
                   r"|(?P<string>'(?:[^'\\]|\\[\s\S]|'')*'|\"(?:[^\"\\]|\\[\s\S]|\"\")*\")|(?P<ident>`(?:[^`]|``)*`)"
                   r"|(?P<number>0x[0-9a-fA-F]+|\d+(?:\.\d*)?(?:[eE][+-]?\d+)?)"
                   r"|(?P<word>[A-Za-z_][A-Za-z_0-9]*)|(?P<symbol>[-+(),;=.])")
NAME = re.compile(r'^`([A-Za-z_][A-Za-z_0-9]*)`$')
FORBIDDEN_DDL = set('SELECT UNION PROCEDURE FUNCTION EVENT TRIGGER INTO OUTFILE INFILE DIRECTORY TABLESPACE PARTITION AS DO PREPARE EXECUTE CALL LOAD GRANT REVOKE DROP RENAME TRUNCATE'.split())
DDL_FUNCTIONS = set('VARCHAR CHAR INT INTEGER BIGINT TINYINT SMALLINT MEDIUMINT DECIMAL NUMERIC DOUBLE FLOAT DATETIME TIMESTAMP TIME ENUM SET VARBINARY BINARY BIT KEY CURRENT_TIMESTAMP CHECK JSON_VALID'.split())
HEADER = b"SET NAMES utf8mb4;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET time_zone='+00:00';\nSET FOREIGN_KEY_CHECKS=0;\n"
FOOTER = b'SET FOREIGN_KEY_CHECKS=1;\n'


def identifier(token):
    match = NAME.fullmatch(token)
    if not match:
        raise ValueError('simple_local_identifier_required')
    return match[1]


def statements(text):
    tokens = []; position = 0
    for match in TOKEN.finditer(text):
        if match.start() != position:
            raise ValueError('unsupported_sql_token')
        position = match.end(); kind = match.lastgroup; value = match[0]
        if kind == 'space':
            continue
        if kind == 'comment':
            if value.startswith('/*!') and not re.fullmatch(
                    r'/\*!40101 SET (?:@OLD_[A-Z_]+=@@[A-Z_]+|NAMES utf8mb4|[A-Z_]+=@OLD_[A-Z_]+) \*/', value):
                raise ValueError('executable_comment_rejected')
            if value.startswith('/*M!'):
                raise ValueError('executable_comment_rejected')
            continue
        if value == ';':
            if tokens:
                yield tokens
                tokens = []
        else:
            tokens.append((kind, value))
    if position != len(text) or tokens:
        raise ValueError('unterminated_or_unsupported_sql')


def validate_statement(tokens, tables, migrations):
    values = [value for _, value in tokens]
    upper = [value.upper() if kind == 'word' else value for kind, value in tokens]
    if upper in [['START', 'TRANSACTION'], ['COMMIT']]:
        return None
    if upper[:1] == ['SET']:
        normalized=[v[1:-1] if k=='string' else v.upper() for k,v in tokens]
        if normalized not in [['SET','SQL_MODE','=','NO_AUTO_VALUE_ON_ZERO'], ['SET','TIME_ZONE','=','+00:00']]:
            raise ValueError('unexpected_session_statement')
        return None
    if upper[:2] == ['CREATE', 'TABLE']:
        table = identifier(values[2])
        if table in tables or values[3] != '(':
            raise ValueError('duplicate_or_invalid_table')
        if any(kind == 'word' and value.upper() in FORBIDDEN_DDL for kind, value in tokens[3:]) \
                or any(value == '.' for kind, value in tokens if kind == 'symbol'):
            raise ValueError('unsafe_table_definition')
        validate_ddl_functions(tokens)
        if upper[-10:].count('INNODB') != 1:
            raise ValueError('innodb_snapshot_required')
        depth=0; columns=[]; exact_numeric=[]
        for i,(kind,value) in enumerate(tokens[3:],3):
            if value=='(': depth+=1
            if value==')': depth-=1
            if depth==1 and kind=='ident' and values[i-1] in ['(', ',']:
                columns.append(identifier(value))
                if upper[i+1] in ['TINYINT','SMALLINT','MEDIUMINT','INT','INTEGER','BIGINT','DECIMAL','NUMERIC']:
                    exact_numeric.append(columns[-1])
        if not columns or len(set(columns))!=len(columns):
            raise ValueError('invalid_columns')
        tables[table]={'columns':columns,'rows':0,'insert_statements':0,
                       '_numeric':{c:Decimal(0) for c in exact_numeric},'_numeric_seen':set(),
                       'index_names':[],'foreign_key_names':[]}
        return table
    if upper[:2] == ['INSERT', 'INTO']:
        table=identifier(values[2])
        if table not in tables or values[3]!='(':
            raise ValueError('insert_requires_declared_table_and_columns')
        end=values.index(')',4)
        columns=[identifier(values[i]) for i in range(4,end,2)]
        if values[4:end] != [x for i,c in enumerate(columns) for x in ([f'`{c}`'] if i==len(columns)-1 else [f'`{c}`',','])] \
                or columns!=tables[table]['columns'] or upper[end+1]!='VALUES':
            raise ValueError('insert_column_order_changed')
        cursor=end+2; rows=0
        while cursor<len(tokens):
            if values[cursor]!='(': raise ValueError('literal_row_required')
            cursor+=1; row=[]
            for index in range(len(columns)):
                kind,value=tokens[cursor]; sign=''
                if value in ['-','+']:
                    sign=value; cursor+=1; kind,value=tokens[cursor]
                    if kind!='number': raise ValueError('numeric_sign_required')
                if kind not in ['string','number'] and not (kind=='word' and value.upper()=='NULL'):
                    raise ValueError('literal_values_only')
                row.append(sign+value); cursor+=1
                column=columns[index]
                if column in tables[table]['_numeric']:
                    numeric_value=sign+value
                    if kind=='string' and re.fullmatch(r"['\"][-+]?\d+(?:\.\d+)?['\"]",value):
                        numeric_value=value[1:-1]
                    if (kind=='number' and not value.lower().startswith('0x')) or numeric_value!=sign+value:
                        with localcontext() as decimal_context:
                            decimal_context.prec=80
                            tables[table]['_numeric'][column]+=Decimal(numeric_value)
                        tables[table]['_numeric_seen'].add(column)
                    elif not(kind=='word' and value.upper()=='NULL'):
                        tables[table]['_numeric'].pop(column)
                if values[cursor]!=(',' if index<len(columns)-1 else ')'):
                    raise ValueError('literal_row_width_changed')
                cursor+=1
            rows+=1
            if table=='migrations':
                migration=row[columns.index('migration')]
                if not re.fullmatch(r"'[A-Za-z0-9_.-]+'",migration):
                    raise ValueError('invalid_migration_name')
                migrations.append(migration[1:-1])
            if cursor<len(tokens):
                if values[cursor]!=',': raise ValueError('insert_suffix_rejected')
                cursor+=1
                if cursor==len(tokens): raise ValueError('trailing_insert_comma')
        tables[table]['rows']+=rows; tables[table]['insert_statements']+=1
        return table
    if upper[:2] == ['ALTER','TABLE']:
        table=identifier(values[2])
        if table not in tables or upper[3] not in ['ADD','MODIFY']:
            raise ValueError('alter_requires_declared_table')
        if any(kind=='word' and value.upper() in FORBIDDEN_DDL for kind,value in tokens[3:]) \
                or any(value=='.' for kind,value in tokens if kind=='symbol'):
            raise ValueError('unsafe_alter_definition')
        validate_ddl_functions(tokens)
        for i,word in enumerate(upper):
            if word=='REFERENCES' and identifier(values[i+1]) not in tables:
                raise ValueError('foreign_key_requires_declared_table')
            if word=='ADD':
                if upper[i+1:i+3]==['PRIMARY','KEY']:
                    tables[table]['index_names'].append('PRIMARY')
                elif upper[i+1:i+3]==['UNIQUE','KEY']:
                    tables[table]['index_names'].append(identifier(values[i+3]))
                elif upper[i+1]=='KEY':
                    tables[table]['index_names'].append(identifier(values[i+2]))
                elif upper[i+1]=='CONSTRAINT':
                    tables[table]['foreign_key_names'].append(identifier(values[i+2]))
        return table
    raise ValueError('statement_not_allowlisted')


def validate_ddl_functions(tokens):
    for index,(kind,value) in enumerate(tokens[:-1]):
        if kind=='word' and tokens[index+1][1]=='(' and value.upper() not in DDL_FUNCTIONS:
            raise ValueError('ddl_function_rejected')
        if kind=='word' and value.upper()=='DEFAULT':
            next_kind,next_value=tokens[index+1]
            if next_kind not in ['string','number'] and next_value.upper() not in ['NULL','CURRENT_TIMESTAMP','-','+','CHARSET','CHARACTER','COLLATE']:
                raise ValueError('ddl_default_expression_rejected')


def prepare(source, output, expected_hash):
    if source.is_symlink() or not source.is_file() or output.exists():
        raise ValueError('regular_source_and_new_artifact_required')
    raw=source.read_bytes()
    digest=hashlib.sha256(raw).hexdigest()
    if digest!=expected_hash: raise ValueError('source_checksum_changed')
    tables={}; migrations=[]; statements_count=collections.Counter(); canonical=hashlib.sha256(); size=0
    try:
        with output.open('xb') as file, gzip.GzipFile(filename='',fileobj=file,mode='wb',mtime=0) as archive:
            def write(data):
                nonlocal size
                archive.write(data); canonical.update(data); size+=len(data)
            write(HEADER)
            for tokens in statements(raw.decode('utf-8-sig')):
                selected=validate_statement(tokens,tables,migrations)
                if selected is not None:
                    statements_count[tokens[0][1].upper()]+=1
                    write((' '.join(value for _,value in tokens)+';\n').encode('utf-8'))
            write(FOOTER)
        for spec in tables.values():
            numeric=spec.pop('_numeric'); seen=spec.pop('_numeric_seen')
            spec['numeric_sums']={c:format(total,'f') for c,total in numeric.items() if c in seen}
        return {'schema':1,'purpose':'quarantined_legacy_snapshot','source_sha256':digest,'source_bytes':len(raw),
                'canonical_sha256':canonical.hexdigest(),'canonical_bytes':size,
                'gzip_sha256':hashlib.sha256(output.read_bytes()).hexdigest(),'gzip_bytes':output.stat().st_size,
                'table_count':len(tables),'tables':tables,'migrations':migrations,'statements':dict(statements_count)}
    except BaseException:
        # Only remove the artifact exclusively created by this attempt.
        output.unlink(missing_ok=True)
        raise


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source',type=Path,required=True)
    parser.add_argument('--output',type=Path,required=True)
    parser.add_argument('--sha256',required=True)
    parser.add_argument('--report',type=Path,required=True)
    args=parser.parse_args()
    try:
        report=prepare(args.source,args.output,args.sha256)
        args.report.write_text(json.dumps(report,indent=2),encoding='utf-8')
        print(json.dumps({k:report[k] for k in ['source_sha256','source_bytes','canonical_sha256','gzip_bytes','table_count','statements']}))
    except Exception as error:
        # Never include SQL text or values in errors.
        print(json.dumps({'error':'snapshot_validation_failed','type':type(error).__name__,
                          'reason':str(error) if isinstance(error,ValueError) else 'validation_failed'}))
        raise SystemExit(3)
