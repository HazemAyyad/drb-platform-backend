"""Exercise only named synthetic employee accounts on the two claimed retail staging shops.

No real employees, provider calls, fake FCM registration, payroll payout, or original hosts.
The report contains statuses/booleans, never credentials, bearer tokens or signed media URLs.
"""
import argparse
import base64
from datetime import datetime, timedelta, timezone
import json
from pathlib import Path
import ssl
import urllib.error
import urllib.parse
import urllib.request
import uuid
from verify_push_https import DOMAIN, SHOPS, NoRedirect

EMPLOYEES = {'doctor_bike_preview': ('staff@bike.test', 'QA موظف دكتور بايك'),
             'altamayoz_preview': ('staff@tamayoz.test', 'QA موظف التميّز')}
PNG = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aS2sAAAAASUVORK5CYII=')


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--access',type=Path,required=True)
    parser.add_argument('--output',type=Path,required=True)
    parser.add_argument('--communications-only',action='store_true',help='Exercise reminders/suggestions without attendance, loans or tasks')
    parser.add_argument('--support-only',action='store_true',help='Exercise synthetic employee help desk threads and private attachments')
    args=parser.parse_args()
    if args.communications_only and args.support_only: raise ValueError('one_acceptance_mode_required')
    access=json.loads(args.access.read_text(encoding='utf-8-sig'))
    if access['domain']!=DOMAIN: raise ValueError('access_scope_mismatch')
    opener=urllib.request.build_opener(NoRedirect(),urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    checks=[]
    run=uuid.uuid4().hex[:8]
    contexts=[]
    central=None
    def save():
        args.output.write_text(json.dumps(dict(domain=DOMAIN,run_id=run,checks=checks),indent=2,ensure_ascii=False),encoding='utf-8')
    def check(label, passed):
        checks.append(dict(check=label,passed=bool(passed))); save()
        if not passed: raise ValueError('failed:'+label)
    def call(label,path,store=None,body=None,token=None,expected=(200,),method=None,operation=None,raw=None,content_type=None,binary=False):
        target=urllib.parse.urlsplit('https://'+DOMAIN+path)
        if target.scheme!='https' or target.hostname!=DOMAIN or target.port not in (None,443) or not target.path.startswith('/api/'):
            raise ValueError('request_scope_required')
        headers={'Accept':'application/json','lang':'ar'}
        if store: headers['X-Store-ID']=store
        if token: headers['Authorization']='Bearer '+token
        if operation: headers['X-Operation-ID']=operation
        if raw is None and body is not None:
            raw=json.dumps(body,ensure_ascii=False).encode(); content_type='application/json'
        if content_type: headers['Content-Type']=content_type
        request=urllib.request.Request(target.geturl(),data=raw,headers=headers,method=method or ('POST' if raw is not None else 'GET'))
        try: response=opener.open(request,timeout=40)
        except urllib.error.HTTPError as error: response=error
        with response:
            status=response.status; data=response.read(2*1024*1024); meta={key.lower():value for key,value in response.headers.items()}
        checks.append(dict(check=label,status=status,passed=status in expected)); save()
        if status not in expected: raise ValueError('unexpected_status:'+label)
        if binary: return data,meta
        try: return json.loads(data)
        except (ValueError,UnicodeError): raise ValueError('non_json:'+label) from None
    def write(label,path,store,body,token,nonce=None,method=None):
        result=call(label,path,store,body,token,operation=nonce or str(uuid.uuid4()),method=method,expected=(200,201))
        check(label+':business_success',result.get('status')=='success')
        return result
    def media(label,url,expected=(200,)):
        parsed=urllib.parse.urlsplit(url)
        if parsed.scheme!='https' or parsed.hostname!=DOMAIN or not parsed.path.startswith('/api/platform-media/'):
            raise ValueError('private_media_scope_required')
        return call(label,parsed.path+('?'+parsed.query if parsed.query else ''),expected=expected,binary=True)
    try:
        call('anonymous_employee_home_denied','/api/employee/home/data',expected=(401,403))
        central=call('synthetic_owner_login','/api/platform/auth/login',body=access['owner'])['platform_token']
        for index,(role,slug,store) in enumerate(SHOPS):
            email,name=EMPLOYEES[role]
            owner=call(slug+':select_owner_store','/api/platform/stores/'+store+'/switch',body={},token=central)['store_token']
            existing=call(slug+':employee_list','/api/employees',store,token=owner)
            check(slug+':employee_list_success',existing.get('status')=='success')
            matches=[row for row in existing['employees'] if row.get('employee_name')==name]
            if not matches:
                body=dict(name=name,email=email,password='password',password_confirmation='password',phone='+970 59900022'+str(index+1),
                          hour_work_price=20,overtime_work_price=30,number_of_work_hours=8,start_work_time='09:00',weekly_days_off=['friday'],permissions=[])
                nonce=str(uuid.uuid5(uuid.NAMESPACE_URL,DOMAIN+store+email+':employee-qa-v1'))
                created=write(slug+':create_synthetic_employee','/api/create/employee',store,body,owner,nonce)
                employee_id=int(created['employee_id'])
            else:
                check(slug+':one_named_qa_employee',len(matches)==1)
                employee_id=int(matches[0]['id'])
            session=call(slug+':employee_login','/api/platform/auth/login',body=dict(email=email,password='password'))['platform_token']
            context=dict(store=store,slug=slug,owner=owner,session=session)
            contexts.append(context)
            stores=call(slug+':employee_memberships','/api/platform/stores',token=session)['stores']
            check(slug+':one_employee_membership',len(stores)==1 and stores[0]['id']==store and stores[0]['role']=='employee')
            token=call(slug+':employee_select','/api/platform/stores/'+store+'/switch',body={},token=session)['store_token']
            me=call(slug+':employee_identity','/api/me',store,{},token)
            check(slug+':role_and_local_id',me['user']['type']=='employee' and int(me['user']['employee']['id'])==employee_id)
            home=call(slug+':employee_home','/api/employee/home/data',store,token=token)
            check(slug+':own_home',home['employee_details']['user']['name']==name)
            call(slug+':foreign_employee_selector_denied','/api/employee/home/data?employee_id=999',store,token=token,expected=(403,))
            call(slug+':payroll_privilege_denied','/api/payroll/employees',store,token=token,expected=(403,))
            call(slug+':foreign_store_header_denied','/api/employee/home/data',SHOPS[1-index][2],token=token,expected=(401,403))
            if args.support_only:
                context['token']=token
                prefix='/api/platform-employee-support/conversations'
                body=dict(subject='QA '+slug+' help '+run,message='Synthetic employee help message')
                nonce=str(uuid.uuid4())
                created=write(slug+':create_help_thread',prefix,store,body,token,nonce)
                replay=write(slug+':replay_help_thread',prefix,store,body,token,nonce)
                thread=created['conversation']['id']
                first=created['support_message']['id']
                check(slug+':same_help_thread_after_replay',created==replay)
                own=call(slug+':own_help_thread',prefix+'/'+str(thread),store,token=token)
                check(slug+':own_help_role',own['can_manage_support'] is False and own['conversation']['employee_id']==employee_id)
                call(slug+':customer_inbox_excludes_employee_thread','/api/platform-support/conversations/'+str(thread),store,token=owner,expected=(404,))
                call(slug+':legacy_help_endpoint_denied','/api/support/conversations',store,token=token,expected=(503,))
                boundary='qa-'+uuid.uuid4().hex
                message_id=str(uuid.uuid4())
                multipart=('--'+boundary+'\r\nContent-Disposition: form-data; name="message"\r\n\r\nSynthetic attached help message\r\n--'+boundary+'\r\nContent-Disposition: form-data; name="client_message_id"\r\n\r\n'+message_id+'\r\n--'+boundary+'\r\nContent-Disposition: form-data; name="attachments[0]"; filename="synthetic-proof.png"\r\nContent-Type: image/png\r\n\r\n').encode()+PNG+('\r\n--'+boundary+'--\r\n').encode()
                path=prefix+'/'+str(thread)+'/messages'
                uploaded=call(slug+':upload_help_attachment',path,store,token=token,operation=str(uuid.uuid4()),raw=multipart,
                              content_type='multipart/form-data; boundary='+boundary,expected=(201,))
                url=uploaded['support_message']['attachments'][0]['url']
                image,headers=media(slug+':private_help_attachment_read',url)
                check(slug+':private_help_exact_bytes',image==PNG and 'no-store' in headers.get('cache-control','') and headers.get('x-content-type-options')=='nosniff')
                retry=call(slug+':help_message_identity_replay',path,store,token=token,operation=str(uuid.uuid4()),raw=multipart,
                           content_type='multipart/form-data; boundary='+boundary,expected=(200,))
                check(slug+':no_duplicate_help_attachment_message',retry['replayed'] is True and retry['support_message']['id']==uploaded['support_message']['id'])
                reply=write(slug+':owner_help_reply',path,store,dict(message='Synthetic support reply',client_message_id=str(uuid.uuid4())),owner)
                last=reply['support_message']['id']
                result=write(slug+':owner_partial_help_read',prefix+'/'+str(thread)+'/read',store,dict(last_seen_message_id=first),owner)
                check(slug+':later_help_message_stays_unread',result['conversation']['support_unread_count']==1)
                write(slug+':employee_help_read',prefix+'/'+str(thread)+'/read',store,dict(last_seen_message_id=last),token)
                write(slug+':employee_help_typing',prefix+'/'+str(thread)+'/typing',store,dict(is_typing=True),token)
                write(slug+':help_reaction',prefix+'/'+str(thread)+'/messages/'+str(last)+'/reaction',store,dict(reaction='👍'),token)
                call(slug+':employee_close_help_denied',prefix+'/'+str(thread)+'/status',store,dict(status='closed'),token,
                     method='PUT',operation=str(uuid.uuid4()),expected=(403,))
                write(slug+':owner_close_help',prefix+'/'+str(thread)+'/status',store,dict(status='closed'),owner,method='PUT')
                call(slug+':closed_help_send_denied',path,store,dict(message='Closed',client_message_id=str(uuid.uuid4())),token,
                     operation=str(uuid.uuid4()),expected=(409,))
                context.update(proof=url,thread=thread)
                continue
            if args.communications_only:
                context['token']=token
                marker='QA '+slug+' communications '+run
                body=dict(employee_ids=[employee_id],title=marker,scheduled_at=(datetime.now(timezone.utc)+timedelta(hours=1)).isoformat())
                nonce=str(uuid.uuid4())
                created=write(slug+':create_reminder','/api/employee-reminders',store,body,owner,nonce)
                replay=write(slug+':replay_reminder','/api/employee-reminders',store,body,owner,nonce)
                check(slug+':one_reminder_after_replay',created==replay and len(created['reminders'])==1)
                reminder=created['reminders'][0]
                occurrence=reminder['occurrences'][0]['id']
                own=call(slug+':own_reminders','/api/employee/reminders',store,token=token)
                check(slug+':own_reminder_present',any(row['id']==occurrence and row['employee_id']==employee_id for row in own['reminders']['data']))
                call(slug+':reminder_management_denied','/api/employee-reminders',store,token=token,expected=(403,))
                write(slug+':snooze_reminder','/api/employee/reminders/'+str(occurrence)+'/snooze',store,dict(minutes=15),token)
                nonce=str(uuid.uuid4())
                write(slug+':finish_reminder','/api/employee/reminders/'+str(occurrence)+'/done',store,{},token,nonce)
                write(slug+':replay_finish_reminder','/api/employee/reminders/'+str(occurrence)+'/done',store,{},token,nonce)
                body=dict(title=marker,message='Synthetic employee proposal',is_anonymous=True)
                nonce=str(uuid.uuid4())
                idea=write(slug+':create_suggestion','/api/employee/suggestions',store,body,token,nonce)
                replay=write(slug+':replay_suggestion','/api/employee/suggestions',store,body,token,nonce)
                check(slug+':one_suggestion_after_replay',idea==replay)
                suggestion=idea['suggestion']['id']
                inbox=call(slug+':admin_suggestions','/api/admin/employee-suggestions?search='+urllib.parse.quote(marker),store,token=owner)
                rows=inbox['suggestions']['data']
                check(slug+':anonymous_identity_hidden',len(rows)==1 and rows[0]['id']==suggestion and rows[0]['employee_id'] is None and rows[0]['employee_name']=='مخفي')
                call(slug+':suggestion_management_denied','/api/admin/employee-suggestions',store,token=token,expected=(403,))
                write(slug+':review_suggestion','/api/admin/employee-suggestions/'+str(suggestion),store,dict(status='reviewed',admin_note='QA reviewed'),owner,method='PUT')
                own=call(slug+':own_suggestions','/api/employee/suggestions',store,token=token)
                check(slug+':review_visible_to_author',any(row['id']==suggestion and row['admin_note']=='QA reviewed' for row in own['suggestions']['data']))
                call(slug+':suggestion_selector_denied','/api/employee/suggestions?employee_id=999',store,token=token,expected=(403,))
                continue
            settings=call(slug+':own_bootstrap_settings','/api/app/settings',store,token=token)
            check(slug+':settings_available',settings.get('status')=='success')
            qr=call(slug+':generate_private_qr','/api/qr-generation',store,token=owner)
            code=qr.get('qr_data') or qr.get('code_text')
            if not code and isinstance(qr.get('qr'),dict): code=qr['qr'].get('qr_data') or qr['qr'].get('code_text')
            check(slug+':qr_is_store_bound',isinstance(code,str) and code.startswith('rp:'+store+':'))
            request_id=str(uuid.uuid4())
            first=call(slug+':checkin','/api/qr-scan',store,dict(qr_data=code,request_id=request_id),token)
            replay=call(slug+':checkin_replay','/api/qr-scan',store,dict(qr_data=code,request_id=request_id),token)
            check(slug+':replay_is_still_checkin',first.get('scan')=='in' and replay.get('scan')=='in')
            out=call(slug+':checkout','/api/qr-scan',store,dict(qr_data=code,request_id=str(uuid.uuid4())),token)
            check(slug+':checkout_success',out.get('scan')=='out')
            history=call(slug+':attendance_history','/api/employee/my/attendance/history',store,token=token)
            check(slug+':own_history',int(history['employee']['id'])==employee_id)
            write(slug+':pending_advance_request','/api/employee/add/loan/order',store,dict(loan_value=5),token)
            orders=call(slug+':own_orders','/api/employee/orders',store,token=token)
            check(slug+':loan_stays_pending',any(row.get('type')=='loan' and row.get('status')=='pending' for row in orders['orders']))
            now=datetime.now(timezone.utc)
            task_body=dict(name='QA Employee acceptance '+run,employee_id=employee_id,points=5,task_recurrence='noRepeat',
                           start_time=(now-timedelta(days=1)).strftime('%Y-%m-%d %H:%M:%S'),end_time=(now+timedelta(days=1)).strftime('%Y-%m-%d %H:%M:%S'),
                           is_forced_to_upload_img=True,proof_media_type='image',requires_admin_review=True)
            task_id=write(slug+':create_assigned_task','/api/create/employee/task',store,task_body,owner)['employee_task_id']
            write(slug+':start_own_task','/api/employee/task/start',store,dict(employee_task_id=task_id),token)
            boundary='qa-'+uuid.uuid4().hex
            multipart=('--'+boundary+'\r\nContent-Disposition: form-data; name="employee_task_id"\r\n\r\n'+str(task_id)+'\r\n--'+boundary+'\r\nContent-Disposition: form-data; name="employee_img[]"; filename="synthetic-proof.png"\r\nContent-Type: image/png\r\n\r\n').encode()+PNG+('\r\n--'+boundary+'--\r\n').encode()
            uploaded=call(slug+':upload_private_proof','/api/employee/edit/employee/task/images',store,token=token,operation=str(uuid.uuid4()),raw=multipart,content_type='multipart/form-data; boundary='+boundary)
            check(slug+':proof_saved',uploaded.get('status')=='success')
            details=call(slug+':own_task_details','/api/show/employee/task',store,dict(employee_task_id=task_id),token)
            url=details['employee_task']['employee_img'][0]
            parsed=urllib.parse.urlsplit(url)
            segments=parsed.path.split('/',7)
            check(slug+':media_capability_without_query',not parsed.query and len(segments)==8 and segments[5].isdigit() and len(segments[6])==64)
            image,headers=media(slug+':private_proof_read',url)
            check(slug+':proof_exact_private_bytes',image==PNG and 'no-store' in headers.get('cache-control','') and headers.get('x-content-type-options')=='nosniff')
            media(slug+':forged_proof_denied',url.replace('/'+segments[6]+'/', '/'+'0'*64+'/'),expected=(404,))
            media(slug+':expired_proof_denied',url.replace('/'+segments[5]+'/', '/1/'),expected=(404,))
            media(slug+':foreign_store_proof_denied',url.replace(store,SHOPS[1-index][2]),expected=(404,))
            write(slug+':submit_own_task','/api/employee/task/submit',store,dict(employee_task_id=task_id),token)
            call(slug+':self_review_denied','/api/employee/task/approve',store,dict(employee_task_id=task_id),token,expected=(403,),operation=str(uuid.uuid4()))
            nonce=str(uuid.uuid4())
            write(slug+':owner_review','/api/employee/task/approve',store,dict(employee_task_id=task_id),owner,nonce)
            write(slug+':owner_review_replay','/api/employee/task/approve',store,dict(employee_task_id=task_id),owner,nonce)
            call(slug+':private_inbox','/api/employee/notifications',store,token=token)
            context.update(token=token,proof=url,qr=code)
        if args.communications_only:
            print(json.dumps(dict(complete=True,mode='communications',checks=len(checks),passed=all(c['passed'] for c in checks),real_employees_touched=False)))
            return
        if args.support_only:
            call('end_first_help_session','/api/platform/auth/logout',body={},token=contexts[0]['session'])
            contexts[0]['session']=None
            media('revoked_help_attachment_denied',contexts[0]['proof'],expected=(404,))
            call('second_help_store_still_available','/api/platform-employee-support/conversations/'+str(contexts[1]['thread']),contexts[1]['store'],token=contexts[1]['token'])
            print(json.dumps(dict(complete=True,mode='employee_support',checks=len(checks),passed=all(c['passed'] for c in checks),real_employees_touched=False)))
            return
        foreign=call('cross_store_qr_denied','/api/qr-scan',contexts[1]['store'],dict(qr_data=contexts[0]['qr'],request_id=str(uuid.uuid4())),contexts[1]['token'])
        check('cross_store_qr_business_denied',foreign.get('status')=='error')
        call('end_first_employee_session','/api/platform/auth/logout',body={},token=contexts[0]['session'])
        contexts[0]['session']=None
        media('revoked_employee_proof_denied',contexts[0]['proof'],expected=(404,))
        call('second_store_still_available','/api/employee/home/data',contexts[1]['store'],token=contexts[1]['token'])
        print(json.dumps(dict(complete=True,checks=len(checks),passed=all(c['passed'] for c in checks),synthetic_accounts=[item[0] for item in EMPLOYEES.values()],real_employees_touched=False)))
    finally:
        for context in contexts:
            if context.get('session'):
                try: call(context['slug']+':end_qa_employee_session','/api/platform/auth/logout',body={},token=context['session'])
                except Exception: pass
        if central:
            try: call('end_qa_owner_session','/api/platform/auth/logout',body={},token=central)
            except Exception: pass


if __name__=='__main__':
    try: main()
    except Exception as error:
        print(json.dumps(dict(error='employee_https_verification_failed',type=type(error).__name__,check=str(error) if isinstance(error,ValueError) else 'transport_or_contract')))
        raise SystemExit(3)
