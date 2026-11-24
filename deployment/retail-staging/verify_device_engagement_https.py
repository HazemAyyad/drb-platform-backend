"""Check synthetic campaign frequency and isolated inboxes over verified HTTPS."""
import argparse
import json
from pathlib import Path
import time
import urllib.error
import urllib.request
import uuid

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--access', type=Path, required=True)
parser.add_argument('--output', type=Path, required=True)
args = parser.parse_args()
domain = 'retail-platform.dr-bike.shop'
access = json.loads(args.access.read_text(encoding='utf-8-sig'))
assert access['domain'] == domain
opener = urllib.request.build_opener(NoRedirect())
checks = []
tokens = []
stores = [('doctor_bike_preview', 'store-a', '11111111-1111-4111-8111-111111111111'),
          ('altamayoz_preview', 'altamayoz', '33333333-3333-4333-8333-333333333333')]

def call(label, path, method='GET', body=None, headers=None, expected=200):
    assert path.startswith('/api/platform/')
    time.sleep(.3)
    request = urllib.request.Request('https://'+domain+path, method=method,
        headers={'Accept': 'application/json', 'Content-Type': 'application/json', **(headers or {})},
        data=None if body is None else json.dumps(body).encode())
    try:
        response = opener.open(request, timeout=40)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        checks.append({'check': label, 'status': response.status, 'expected': expected})
        assert response.status == expected, label
        return json.load(response)

try:
    for role, slug, store in stores:
        base = '/api/platform/customer/stores/'+slug+'/'
        headers = {'X-Store-ID': store}
        login = call(slug+' login', base+'login', 'POST', access['customers'][role]['retail'], headers)
        headers['Authorization'] = 'Bearer '+login['token']
        tokens.append((base, headers.copy()))
        inbox = call(slug+' inbox', base+'notifications', headers=headers)
        assert inbox['store']['id'] == store
        rows = [row for row in inbox['rows'] if row['title'].startswith('QA8 '+slug+' — ')]
        assert len(rows) == 3 and all(row['is_read'] is False for row in rows)
        by_kind = {row['title'].split(' — ')[1]: row for row in rows}
        assert by_kind['product']['destination'] == {'destination_type': 'listing', 'destination_id': 1}
        assert by_kind['home']['destination'] == {'destination_type': 'home'}
        assert by_kind['unavailable']['destination'] is None
        assert all(other_slug not in row['title'] for _, other_slug, _ in stores if other_slug != slug for row in inbox['rows'])
        headers.update({'X-Store-Visitor-ID': str(uuid.uuid4()), 'X-Store-Session-ID': str(uuid.uuid4())})
        engagement = call(slug+' eligible campaign', base+'engagement', headers=headers)
        campaign = engagement['popup_campaign']
        assert engagement['store']['id'] == store and campaign['id'] == 1
        assert slug in campaign['title_translations']['en']
        event = {'client_request_id': str(uuid.uuid4()), 'event_receipt': engagement['event_receipt'],
                 'event_type': 'impression', 'target_id': campaign['id']}
        assert call(slug+' impression', base+'engagement', 'POST', event, headers)['replayed'] is False
        assert call(slug+' impression replay', base+'engagement', 'POST', event, headers)['replayed'] is True
        assert call(slug+' once per session', base+'engagement', headers=headers)['popup_campaign'] is None
        click = {**event, 'client_request_id': str(uuid.uuid4()), 'event_type': 'click'}
        assert call(slug+' click', base+'engagement', 'POST', click, headers)['recorded'] is True
        headers['X-Store-Session-ID'] = str(uuid.uuid4())
        assert call(slug+' fresh session', base+'engagement', headers=headers)['popup_campaign']['id'] == campaign['id']
    for index in [0, 1]:
        target_base, target_headers = tokens[1-index]
        foreign = {**target_headers, 'Authorization': tokens[index][1]['Authorization']}
        call('foreign token inbox '+str(index), target_base+'notifications', headers=foreign, expected=401)
finally:
    for base, headers in tokens:
        call('logout '+base.split('/')[-2], base+'logout', 'POST', {}, headers)
report = {'complete': True, 'domain': domain, 'synthetic_only': True, 'checks': checks,
          'inbox_read_state_preserved': True, 'live_android_run': False}
args.output.write_text(json.dumps(report, indent=2), encoding='utf-8')
print(json.dumps({'complete': True, 'passed': len(checks), 'inbox_read_state_preserved': True}))
