<?php
declare(strict_types=1);

/** Source-only employee changes; platform owners and all other tenant users stay intact. */
function u6Plan(PDO $tenant, $central, array $operations): array {
    $result=[];
    foreach ($operations as $operation) {
        msAssert($operation['table']==='users' && in_array((int)$operation['id'],[98,120,121,122,124,125],true),'sql6_user_scope_changed');
        $columns=$operation['columns'];
        $before=$operation['before']===null ? null : d6Literals($tenant,$columns,$operation['before']);
        $after=d6Literals($tenant,$columns,$operation['after']);
        msAssert($after['type']==='employee' && filter_var($after['email'],FILTER_VALIDATE_EMAIL)!==false,'sql6_source_employee_invalid');
        $query=$tenant->prepare('SELECT * FROM users WHERE id=?'); $query->execute([$after['id']]);
        $row=$query->fetch(PDO::FETCH_ASSOC); $current=$row===false ? null : d6Normalized($row);
        $decision=d6Decision($current,$before,$after,$operation['changed'],$columns);
        msAssert(in_array($decision,['insert','update','already'],true),'sql6_current_employee_conflict');
        $member=$central->table('store_memberships')->where('store_id',MS_STORE)->where('tenant_user_id',$after['id'])->first();
        msAssert(!$member || $member->role==='employee','sql6_privileged_employee_denied');
        if ($after['deleted_at']===null) {
            msAssert(!$member && !$central->table('platform_users')->whereRaw('LOWER(email)=?',[strtolower(trim($after['email']))])->exists(),'sql6_new_employee_identity_collision');
            msAssert(in_array(password_get_info($after['password'])['algoName'],['bcrypt','argon2i','argon2id'],true),'sql6_employee_password_invalid');
        }
        $result[]=['id'=>$after['id'],'before'=>$current,'after'=>$after,'changed'=>$operation['changed'],'decision'=>$decision,'membership'=>$member ? (array)$member : null];
    }
    msAssert(count($result)===6,'sql6_user_delta_count_changed');
    return $result;
}

function u6ApplyLocal(PDO $tenant,array $plan): void {
    foreach ($plan as $operation) {
        if ($operation['decision']==='already') continue;
        $after=$operation['after'];
        if ($operation['decision']==='insert') {
            // Legacy device tokens are never imported into the platform.
            $after['fcm_token']=null; $after['remember_token']=null;
            $columns=array_keys($after);
            $query=$tenant->prepare('INSERT INTO users (`'.implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');
            $query->execute(array_values($after));
        } else {
            $columns=$operation['changed'];
            msAssert(array_diff($columns,['email','phone','deleted_at'])===[],'sql6_employee_update_columns_denied');
            $query=$tenant->prepare('UPDATE users SET '.implode(',',array_map(fn($c)=>'`'.$c.'`=?',$columns)).' WHERE id=?');
            $query->execute([...array_map(fn($c)=>$after[$c],$columns),$after['id']]);
        }
    }
}

function u6ApplyIdentity($central,$store,array $plan): array {
    $linked=0; $revoked=0;
    foreach ($plan as $operation) {
        $after=$operation['after'];
        if ($after['deleted_at']===null) {
            $result=app(App\Services\Platform\ExistingEmployeeIdentity::class)->link(MS_STORE,(int)$after['id'],$after['email'],true);
            msAssert($result['applied'] && $result['password_preserved'],'sql6_employee_link_failed'); $linked++;
        } elseif ($operation['membership']!==null) {
            $central->transaction(function () use ($central,$operation,&$revoked) {
                $before=$operation['membership'];
                $member=App\Models\Platform\StoreMembership::lockForUpdate()->findOrFail($before['id']);
                msAssert($member->store_id===MS_STORE && $member->role==='employee' && $member->auth_version===$before['auth_version'],'sql6_employee_membership_changed');
                $member->forceFill(['status'=>'revoked'])->save();
                App\Models\Platform\StoreAccessToken::where('store_id',MS_STORE)->where('membership_id',$member->id)->delete();
                $central->table('platform_push_devices')->where(['store_id'=>MS_STORE,'actor_kind'=>'admin','actor_id'=>$member->platform_user_id])->update(['revoked_at'=>now(),'updated_at'=>now()]);
                app(App\Services\Platform\PlatformAudit::class)->record('identity.sql6_deleted_employee_revoked',$member,null,['store_id'=>MS_STORE,'tenant_user_id'=>(int)$operation['id']]);
                $revoked++;
            });
        }
    }
    return ['employees_linked'=>$linked,'memberships_revoked'=>$revoked];
}
