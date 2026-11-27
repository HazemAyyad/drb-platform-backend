"""Synthetic chat + actual private Pusher round trip on the owned staging only.

Requires websockets in the operator's QA environment. Saves statuses and event
shape, never credentials, bearer tokens, Pusher keys or message content.
"""
import argparse
import asyncio
import json
from pathlib import Path
import re
import ssl
import time
import urllib.error
import urllib.request
import uuid

from verify_push_https import DOMAIN, SHOPS, NoRedirect


async def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--access', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    access = json.loads(args.access.read_text(encoding='utf-8-sig'))
    if access['domain'] != DOMAIN:
        raise ValueError('access_scope_mismatch')
    opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    checks = []

    def call(label, path, store=None, body=None, token=None, expected=(200,), method=None):
        headers = {'Accept': 'application/json', 'Content-Type': 'application/json'}
        if store:
            headers['X-Store-ID'] = store
        if token:
            headers['Authorization'] = 'Bearer '+token
        request = urllib.request.Request('https://'+DOMAIN+path,
            data=json.dumps(body).encode() if body is not None else None,
            headers=headers, method=method or ('POST' if body is not None else 'GET'))
        time.sleep(.35)
        try:
            response = opener.open(request, timeout=30)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            status = response.status
            data = json.loads(response.read(1048576))
        checks.append(dict(check=label, status=status, passed=status in expected))
        args.output.write_text(json.dumps(dict(domain=DOMAIN, checks=checks), indent=2), encoding='utf-8')
        if status not in expected:
            raise ValueError('unexpected_status:'+label)
        return data

    bike, other = SHOPS
    store = bike[2]
    customer_root = '/api/platform/customer/stores/'+bike[1]+'/'
    staff_root = '/api/platform-support/conversations'
    customer_token = central_token = staff_token = None
    sockets = []
    try:
        customer_token = call('synthetic_customer_login', customer_root+'login', store,
            access['customers'][bike[0]]['retail'])['token']
        central_token = call('synthetic_owner_login', '/api/platform/auth/login', body=access['owner'])['platform_token']
        staff_token = call('select_bike_only', '/api/platform/stores/'+store+'/switch', body={}, token=central_token)['store_token']
        descriptors = [call('customer_descriptor', customer_root+'realtime', store, token=customer_token)['realtime'],
            call('staff_descriptor', '/api/platform-realtime', store, token=staff_token)['realtime']]
        call('foreign_store_token_denied', '/api/platform-realtime', other[2], token=staff_token, expected=(401,403))
        call('foreign_customer_store_denied', '/api/platform/customer/stores/'+other[1]+'/realtime', other[2], token=customer_token, expected=(401,403))

        from websockets.asyncio.client import connect

        async def receive(socket, wanted):
            while True:
                frame = json.loads(await socket.recv())
                data = frame.get('data')
                if isinstance(data, str) and data:
                    data = json.loads(data)
                if frame.get('event') == 'pusher:ping':
                    await socket.send(json.dumps(dict(event='pusher:pong', data={})))
                if frame.get('event') == wanted:
                    return frame, data
                if frame.get('event') == 'pusher:error':
                    checks.append(dict(check='provider_error', code=data.get('code') if isinstance(data, dict) else None))
                    raise ValueError('provider_subscription_failed')

        async def subscribe(index, descriptor, token, auth_path, other_channel):
            key, cluster, channel = [descriptor[k] for k in ('key','cluster','channel')]
            checks.append(dict(check='descriptor_shape_'+str(index),
                key_valid=bool(re.fullmatch('[a-zA-Z0-9]{3,120}', key)),
                cluster_valid=bool(re.fullmatch('[a-z]{2}[0-9]{0,2}', cluster)),
                channel_owned=channel.startswith('private-rp-v1-staging-'+store+'-')))
            checks[-1]['passed'] = all(checks[-1][field] for field in ('key_valid','cluster_valid','channel_owned'))
            if (not re.fullmatch('[a-zA-Z0-9]{3,120}', key) or not re.fullmatch('[a-z]{2}[0-9]{0,2}', cluster)
                    or not channel.startswith('private-rp-v1-staging-'+store+'-')):
                raise ValueError('unexpected_descriptor')
            socket = await connect('wss://ws-'+cluster+'.pusher.com/app/'+key+'?protocol=7&client=retail-platform-qa&version=1.0.0',
                open_timeout=20, close_timeout=3, ping_interval=None, proxy=None)
            sockets.append(socket)
            _, connection = await asyncio.wait_for(receive(socket, 'pusher:connection_established'), 20)
            auth = call('private_authorization_'+str(index), auth_path, store,
                dict(channel_name=channel, socket_id=connection['socket_id']), token)
            call('other_actor_channel_denied_'+str(index), auth_path, store,
                dict(channel_name=other_channel, socket_id=connection['socket_id']), token, expected=(403,))
            if index >= 2:
                call('foreign_shop_channel_denied_'+str(index), auth_path, store,
                    dict(channel_name=descriptors[0]['channel'], socket_id=connection['socket_id']), token, expected=(403,))
            await socket.send(json.dumps(dict(event='pusher:subscribe', data=dict(auth=auth['auth'], channel=channel))))
            frame, _ = await asyncio.wait_for(receive(socket, 'pusher_internal:subscription_succeeded'), 20)
            if frame.get('channel') != channel:
                raise ValueError('subscribed_channel_mismatch')

        for index, descriptor in enumerate(descriptors):
            token, auth_path = (customer_token, customer_root+'realtime/auth') if index == 0 else (staff_token, '/api/platform-realtime/auth')
            await subscribe(index, descriptor, token, auth_path, descriptors[1-index]['channel'])

        async def invalidations(label, wanted_sockets):
            for index in wanted_sockets:
                frame, data = await asyncio.wait_for(receive(sockets[index], 'rp-support-changed'), 20)
                if (frame.get('channel') != descriptors[index]['channel'] or set(data) != {'schema','store_id','type','event_id'}
                        or data['store_id'] != store or data['schema'] != 1 or data['type'] != 'support.changed'):
                    raise ValueError('invalidation_shape_mismatch')
                checks.append(dict(check=label+':private_event_'+str(index), passed=True, content_free=True))

        nonce = str(uuid.uuid4())
        draft = dict(context_type='general', message='Phase9 isolated realtime QA '+nonce, client_message_id=str(uuid.uuid4()))
        created = call('customer_create', customer_root+'support', store, draft, customer_token, expected=(201,))
        conversation = created['conversation']['id']
        await invalidations('customer_create', [0,1])
        call('staff_detail', staff_root+'/'+str(conversation), store, token=staff_token)
        call('non_text_payload_denied', staff_root+'/'+str(conversation)+'/messages', store,
            dict(message=['invalid'], client_message_id=str(uuid.uuid4())), staff_token, expected=(422,))
        call('unaudited_typing_denied', staff_root+'/'+str(conversation)+'/typing', store, {}, staff_token, expected=(503,))
        reply = dict(message='Phase9 isolated staff reply '+nonce, client_message_id=str(uuid.uuid4()))
        first = call('staff_reply', staff_root+'/'+str(conversation)+'/messages', store, reply, staff_token, expected=(201,))
        await invalidations('staff_reply', [0,1])
        replay = call('staff_reply_replay', staff_root+'/'+str(conversation)+'/messages', store, reply, staff_token)
        if replay['support_message']['id'] != first['support_message']['id'] or not replay['replayed']:
            raise ValueError('replay_not_idempotent')
        call('changed_replay_denied', staff_root+'/'+str(conversation)+'/messages', store,
            {**reply, 'message':'changed'}, staff_token, expected=(422,))
        thread = call('customer_reads_staff_reply', customer_root+'support/'+str(conversation), store, token=customer_token)
        if not any(row['id'] == first['support_message']['id'] and row['body'] == reply['message'] for row in thread['messages']):
            raise ValueError('staff_reply_not_visible')
        call('staff_read_cursor', staff_root+'/'+str(conversation)+'/read', store,
            dict(last_seen_message_id=created['message']['id']), staff_token)
        call('end_customer_qa_session', customer_root+'logout', store, {}, customer_token)
        call('logged_out_realtime_denied', customer_root+'realtime', store, token=customer_token, expected=(401,403))
        customer_token = None
        call('close_qa_thread', staff_root+'/'+str(conversation)+'/status', store, dict(status='closed'), staff_token, method='PUT')
        await invalidations('closed_after_customer_logout', [1])
        try:
            await asyncio.wait_for(receive(sockets[0], 'rp-support-changed'), 2)
        except asyncio.TimeoutError:
            checks.append(dict(check='logged_out_session_excluded_from_publish', passed=True))
        else:
            raise ValueError('logged_out_session_received_event')
        # Explicitly approved shared provider, still separate private sessions.
        store = other[2]
        customer_root = '/api/platform/customer/stores/'+other[1]+'/'
        customer_token = call('tamayoz_customer_login', customer_root+'login', store,
            access['customers'][other[0]]['retail'])['token']
        staff_token = call('select_tamayoz_only', '/api/platform/stores/'+store+'/switch', body={}, token=central_token)['store_token']
        descriptors += [call('tamayoz_customer_descriptor', customer_root+'realtime', store, token=customer_token)['realtime'],
            call('tamayoz_staff_descriptor', '/api/platform-realtime', store, token=staff_token)['realtime']]
        shared = all(row['key'] == descriptors[0]['key'] and row['cluster'] == descriptors[0]['cluster'] for row in descriptors)
        checks.append(dict(check='shared_provider_with_distinct_channels', passed=shared and len({row['channel'] for row in descriptors}) == 4))
        if not checks[-1]['passed']:
            raise ValueError('shared_provider_or_scopes_mismatch')
        for index in (2,3):
            token, auth_path = (customer_token, customer_root+'realtime/auth') if index == 2 else (staff_token, '/api/platform-realtime/auth')
            await subscribe(index, descriptors[index], token, auth_path, descriptors[5-index]['channel'])
        created = call('tamayoz_customer_create', customer_root+'support', store,
            dict(context_type='general', message='Phase9 shared provider QA '+nonce, client_message_id=str(uuid.uuid4())),
            customer_token, expected=(201,))
        conversation = created['conversation']['id']
        await invalidations('tamayoz_customer_create', [2,3])
        reply = dict(message='Phase9 shared provider reply '+nonce, client_message_id=str(uuid.uuid4()))
        first = call('tamayoz_staff_reply', staff_root+'/'+str(conversation)+'/messages', store, reply, staff_token, expected=(201,))
        await invalidations('tamayoz_staff_reply', [2,3])
        thread = call('tamayoz_customer_polls_reply', customer_root+'support/'+str(conversation), store, token=customer_token)
        if not any(row['id'] == first['support_message']['id'] and row['body'] == reply['message'] for row in thread['messages']):
            raise ValueError('polling_reply_not_visible')
        call('close_tamayoz_qa_thread', staff_root+'/'+str(conversation)+'/status', store, dict(status='closed'), staff_token, method='PUT')
        await invalidations('tamayoz_closed', [2,3])
    finally:
        for socket in sockets:
            await socket.close()
        if customer_token:
            call('cleanup_customer_session', customer_root+'logout', store, {}, customer_token)
        if central_token:
            call('cleanup_owner_session', '/api/platform/auth/logout', body={}, token=central_token)
        args.output.write_text(json.dumps(dict(domain=DOMAIN, checks=checks), indent=2), encoding='utf-8')
    print(json.dumps(dict(complete=True, checks=len(checks), passed=all(c['passed'] for c in checks))))


if __name__ == '__main__':
    try:
        asyncio.run(main())
    except Exception as error:
        # Never print provider URLs, bearer tokens, response bodies or secrets.
        code = str(error) if re.fullmatch('[a-z_]+(?::[a-z_0-9]+)?', str(error)) else 'provider_or_transport_failure'
        print(json.dumps(dict(error='support_live_check_failed', type=type(error).__name__, code=code)))
        raise SystemExit(3)
