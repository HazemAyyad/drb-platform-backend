<?php
declare(strict_types=1);
function d6Normalized(array $row): array { return array_map(fn($v)=>$v === null ? null : (string)$v,$row); }
function d6Numeric(array $row,array $numeric): array {
    foreach ($numeric as $column) {
        $value=$row[$column] ?? null;
        if ($value===null || !preg_match('/^([+-]?)([0-9]+)(?:\.([0-9]+))?$/D',$value,$match)) continue;
        $whole=ltrim($match[2],'0'); $fraction=rtrim($match[3] ?? '','0');
        $number=($whole==='' ? '0' : $whole).($fraction==='' ? '' : '.'.$fraction);
        $row[$column]=($match[1]==='-' && $number!=='0' ? '-' : '').$number;
    }
    return $row;
}
function d6Equal(array $current,array $expected,array $columns): bool {
    foreach ($columns as $column) if (($current[$column] ?? null) !== ($expected[$column] ?? null)) return false;
    return true;
}
function d6Literals(PDO $db,array $columns,array $values): array {
    $parts=[]; foreach ($columns as $index=>$column) { msAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$column)===1,'sql6_column_invalid'); $parts[]=$values[$index].' AS `'.$column.'`'; }
    return d6Normalized($db->query('SELECT '.implode(',',$parts))->fetch(PDO::FETCH_ASSOC));
}
function d6Decision(?array $current,?array $before,?array $after,array $changed,array $columns): string {
    if ($before === null) return $current === null ? 'insert' : (d6Equal($current,$after,$columns) ? 'already' : 'insert_id_collision');
    if ($after === null) return $current === null ? 'already' : (d6Equal($current,$before,$columns) ? 'delete' : 'delete_platform_changed');
    if ($current === null) return 'update_missing_current';
    if (d6Equal($current,$after,$changed)) return 'already';
    foreach ($changed as $column) if (!d6Equal($current,$before,[$column]) && !d6Equal($current,$after,[$column])) return 'update_platform_changed';
    return 'update';
}
if (defined('D6_LIBRARY_ONLY')) return;
try {
    $input=$envelope['payload'] ?? [];
    if (($input['operation'] ?? '')!=='preview-delta') throw new RuntimeException('sql6_read_only_preview_required');
    define('SQL6_CURRENT_LIBRARY_ONLY',true); eval(base64_decode($envelope['current_library'],true));
    extract(msOpenSql6Current($input),EXTR_OVERWRITE);
    $expectedSource='a5eb4e6eb87062f162660da01ef3e0a3b07c3df25248823ab76e27d6736a3bdf';
    $directory=MS_ROOT.'/shared/sql6-delta-'.substr($expectedSource,0,24);
    msAssert(realpath($directory)===$directory,'sql6_delta_scope_changed');
    $archive=$directory.'/row-delta.json.gz';
    msAssert(is_file($archive) && !is_link($archive) && hash_file('sha256',$archive)===$input['plan']['gzip_sha256'],'sql6_delta_archive_changed');
    $stream=gzopen($archive,'rb'); $raw=''; while(!gzeof($stream)) { $raw.=gzread($stream,1048576); msAssert(strlen($raw)<=100*1024*1024,'sql6_delta_too_large'); } gzclose($stream);
    msAssert(hash('sha256',$raw)===$input['plan']['payload_sha256'],'sql6_delta_payload_changed');
    $payload=json_decode($raw,true,128,JSON_THROW_ON_ERROR);
    msAssert(($payload['purpose'] ?? '')==='reviewed_sql6_row_delta' && $payload['source_sha256']===$expectedSource
        && $payload['previous_sha256']===$snapshot['source_sha256'] && $payload['database']==='u227071417_rp_drbike_next','sql6_delta_identity_changed');
    $tenant->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    $conflicts=[]; $counts=[]; $seen=[]; $decisions=[];
    foreach ($payload['operations'] as $ordinal=>$operation) {
        $table=$operation['table']; $columns=$operation['columns'];
        msAssert(preg_match('/^[a-z][a-z0-9_]*$/D',$table)===1 && isset($snapshot['tables'][$table])
            && (!preg_match('/^(?:online_store_|social_|notification_|admin_notification|admin_device_tokens$|employee_notification|support_|app_settings$|personal_access_tokens$|sessions$|jobs$|failed_jobs$|migrations$|password_reset)/D',$table)),'sql6_delta_table_denied');
        $rename=['maintenance'=>['reciept_time'=>'receipt_time'],'pictures'=>['img'=>'file']][$table] ?? [];
        msAssert($columns===array_map(fn($c)=>$rename[$c] ?? $c,$snapshot['tables'][$table]['columns']) && array_diff($operation['changed'],$columns)===[],'sql6_delta_columns_changed');
        if (!isset($seen[$table])) {
            $schema=$tenant->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC);
            $actual=array_column($schema,'Field');
            msAssert(array_diff($columns,$actual)===[],'sql6_current_columns_changed');
            $seen[$table]=array_column(array_filter($schema,fn($field)=>preg_match('/^(?:tinyint|smallint|mediumint|bigint|int|decimal|numeric|float|double|real)\b/i',$field['Type'])===1),'Field');
        }
        $before=$operation['before']===null ? null : d6Literals($tenant,$columns,$operation['before']);
        $after=$operation['after']===null ? null : d6Literals($tenant,$columns,$operation['after']);
        $id=($after ?? $before)['id'];
        $query=$tenant->prepare('SELECT `'.implode('`,`',$columns).'` FROM `'.$table.'` WHERE id=?'); $query->execute([$id]);
        $row=$query->fetch(PDO::FETCH_ASSOC); $current=$row===false ? null : d6Normalized($row);
        foreach (['before','after','current'] as $variable) if ($$variable!==null) $$variable=d6Numeric($$variable,$seen[$table]);
        $decision=d6Decision($current,$before,$after,$operation['changed'],$columns);
        if ($table==='users' && $decision!=='already' && ($before===null || $after===null || array_intersect($operation['changed'],['email','password','type','is_blocked','deleted_at']))) $decision='user_identity_requires_review';
        $counts[$table][$decision]=($counts[$table][$decision] ?? 0)+1;
        if (!in_array($decision,['insert','update','delete','already'],true)) {
            $states=[];
            foreach ($operation['changed'] as $column) {
                $states[$column]=$current===null ? 'missing' : (($current[$column] ?? null)===($after[$column] ?? null) ? 'after' : ($before!==null && ($current[$column] ?? null)===($before[$column] ?? null) ? 'before' : 'different'));
            }
            $conflict=['table'=>$table,'id'=>$id,'reason'=>$decision,'changed_columns'=>$operation['changed'],'column_states'=>$states];
            if (($table==='boxes' || $table==='employee_details') && $before!==null && $after!==null) {
                $column=$table==='boxes' ? 'total' : 'debts';
                $conflict['amount_review']=['column'=>$column,'before'=>$before[$column],'current'=>$current[$column] ?? null,'after'=>$after[$column]];
            }
            $conflicts[]=$conflict;
        }
        $decisions[]=['ordinal'=>$ordinal,'decision'=>$decision,'current_fingerprint'=>hash('sha256',json_encode($current,JSON_THROW_ON_ERROR))];
    }
    $taskMetadata=[];
    foreach (['employee_task_occurrences','employee_task_occurrence_assignees','employee_task_occurrence_subtasks','employee_task_timeline','users'] as $taskTable) {
        $taskMetadata[$taskTable]=['indexes'=>$tenant->query('SHOW INDEX FROM `'.$taskTable.'`')->fetchAll(PDO::FETCH_ASSOC)];
    }
    $references=$tenant->query("SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    $tenant->exec('ROLLBACK');
    $review=hash('sha256',json_encode([$input['plan'],$decisions],JSON_THROW_ON_ERROR));
    $report=['source_sha256'=>$expectedSource,'review'=>$review,'operations'=>count($decisions),'counts'=>$counts,'conflicts'=>$conflicts,
        'database_writes'=>false,'original_accessed'=>false,'same_database'=>true,'task_metadata'=>$taskMetadata,'foreign_keys'=>$references];
    while(ob_get_level()) ob_end_clean(); echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL;
} catch(Throwable $error) {
    if(isset($tenant) && $tenant instanceof PDO && $tenant->inTransaction()) $tenant->rollBack();
    while(ob_get_level()) ob_end_clean();
    echo json_encode(['error'=>preg_match('/^[a-z][a-z0-9_]{0,89}$/D',$error->getMessage()) ? $error->getMessage() : 'sql6_delta_preview_failed','type'=>get_class($error),'table'=>$table ?? null,'ordinal'=>$ordinal ?? null],JSON_THROW_ON_ERROR).PHP_EOL; exit(3);
}
