"""Verify the two synthetic storefronts through real HTTPS, without logging secrets."""
import argparse
from datetime import datetime, timezone
import json
from pathlib import Path
import ssl
import sys
import time
import urllib.error
import urllib.request
import uuid

DOMAIN = 'retail-platform.dr-bike.shop'
BASE = 'https://'+DOMAIN
STORES = {'doctor_bike_preview': {'slug': 'store-a', 'id': '11111111-1111-4111-8111-111111111111', 'price': 100},
          'altamayoz_preview': {'slug': 'altamayoz', 'id': '33333333-3333-4333-8333-333333333333', 'price': 120}}


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--access', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    access = json.loads(args.access.read_text(encoding='utf-8-sig'))
    if access['domain'] != DOMAIN:
        raise ValueError('Access scope mismatch')
    opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    report = {'domain': DOMAIN, 'synthetic_only': True, 'tls_verified': True,
              'checked_at': datetime.now(timezone.utc).isoformat(), 'checks': [], 'complete': False}

    def call(label, method, path, store=None, body=None, token=None, expected=200, account_role=None, binary=False):
        if not path.startswith('/') or path.startswith('//'):
            raise ValueError('Unexpected request path')
        time.sleep(.25)
        headers = {'Accept': 'application/json', 'User-Agent': 'retail-platform-staging-qa/1'}
        if store:
            headers['X-Store-ID'] = store['id']
        if token:
            headers['Authorization'] = 'Bearer '+token
        if account_role:
            headers['X-Store-Account-Role'] = account_role
        payload = None if body is None else json.dumps(body).encode()
        if payload is not None:
            headers['Content-Type'] = 'application/json'
        request = urllib.request.Request(BASE+path, data=payload, headers=headers, method=method)
        try:
            response = opener.open(request, timeout=40)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            raw = response.read(1024*1024)
            status = response.status
            mime = response.headers.get('Content-Type', '')
        passed = status in expected if isinstance(expected, tuple) else status == expected
        row = {'check': label, 'method': method, 'path': path, 'status': status, 'passed': passed}
        report['checks'].append(row)
        print(json.dumps(row), flush=True)
        if not passed:
            raise RuntimeError('HTTPS check failed: '+label)
        if binary:
            if mime != 'image/png' or not raw.startswith(b'\x89PNG\r\n\x1a\n'):
                raise RuntimeError('Invalid preview media')
            return {}
        if status >= 400:
            return {}
        data = json.loads(raw)
        if 'connection_config' in data or 'database_name' in data or 'password' in data:
            raise RuntimeError('Private fields appeared in public response')
        return data

    try:
        health = call('deployment_health', 'GET', '/deployment-health')
        if not health.get('application_active'):
            raise RuntimeError('Application is gated')
        tokens = {}
        for role, store in STORES.items():
            public = '/api/platform/public/stores/'+store['slug']+'/'
            customer = '/api/platform/customer/stores/'+store['slug']+'/'
            for endpoint in ['startup', 'bootstrap', 'catalog', 'categories', 'home', 'information', 'products/1']:
                data = call(store['slug']+'_'+endpoint.replace('/', '_'), 'GET', public+endpoint, store)
                if data.get('store', {}).get('id') != store['id']:
                    raise RuntimeError('Store identity mismatch')
                if endpoint == 'bootstrap' and not data.get('capabilities', {}).get('checkout'):
                    raise RuntimeError('Checkout is unavailable')
                if endpoint == 'catalog' and len(data.get('rows', [])) != 4:
                    raise RuntimeError('Unexpected public catalog visibility')
            call('scoped_product_image', 'GET', public+'media/preview-product-1.png', store, binary=True)
            login = call('retail_login', 'POST', customer+'login', store, access['customers'][role]['retail'])
            token = login['token']
            if not token.startswith('rsc_'+store['id']+'.'):
                raise RuntimeError('Session binding mismatch')
            tokens[role] = token
            call('retail_me', 'GET', customer+'me', store, token=token)
            options = call('checkout_options', 'GET', customer+'checkout/options', store, token=token)
            address = {'city_id': options['cities'][0]['id'], 'address': 'Synthetic HTTPS QA street 12'}
            below = call('cart_below_minimum', 'PUT', customer+'cart', store, {'listing_id': 1, 'quantity': 4}, token)
            if below['totals']['all_lines_available']:
                raise RuntimeError('Minimum quantity bypass')
            call('reject_below_minimum', 'POST', customer+'checkout/quote', store, address, token, 422)
            for quantity in [5, 6, 10, 11]:
                call('cart_'+str(quantity), 'PUT', customer+'cart', store, {'listing_id': 1, 'quantity': quantity}, token)
                quote = call('quote_'+str(quantity), 'POST', customer+'checkout/quote', store, address, token)['quote']
                unit = store['price'] - 20 if quantity >= 10 else store['price']
                if abs(quote['subtotal'] - quantity*unit) > .001:
                    raise RuntimeError('Authoritative quantity price mismatch')
            order = call('confirm_synthetic_order', 'POST', customer+'checkout/confirm', store, {'quote_id': quote['id']}, token, 201)['order']
            replay = call('confirm_replay', 'POST', customer+'checkout/confirm', store, {'quote_id': quote['id']}, token)
            if not replay.get('replayed') or replay['order']['id'] != order['id']:
                raise RuntimeError('Duplicate confirm')
            cancellation = {'revision': order['cancellation_revision'], 'client_request_id': str(uuid.uuid4())}
            canceled = call('cancel_before_delivery', 'POST', customer+'orders/'+str(order['id'])+'/cancel', store, cancellation, token)
            if canceled['order']['status'] != 'canceled':
                raise RuntimeError('Cancellation failed')
            replay = call('cancel_replay', 'POST', customer+'orders/'+str(order['id'])+'/cancel', store, cancellation, token)
            if not replay.get('replayed'):
                raise RuntimeError('Duplicate cancellation')
            for account in ['dual', 'wholesale']:
                session = call(account+'_login', 'POST', customer+'login', store, access['customers'][role][account])['token']
                me = call(account+'_seller_role', 'GET', customer+'me', store, token=session, account_role='seller')
                if me['account_role'] != 'seller':
                    raise RuntimeError('Wholesale role mismatch')
                catalog = call(account+'_catalog', 'GET', customer+'catalog', store, token=session, account_role='seller')
                if len(catalog['rows']) != 5:
                    raise RuntimeError('Approved wholesale catalog visibility mismatch')
                call(account+'_logout', 'POST', customer+'logout', store, token=session, account_role='seller')
        for role, store in STORES.items():
            other = next(key for key in STORES if key != role)
            call('cross_store_token', 'GET', '/api/platform/customer/stores/'+store['slug']+'/me', store,
                 token=tokens[other], expected=401)
            call('wrong_store_header', 'GET', '/api/platform/public/stores/'+store['slug']+'/bootstrap', STORES[other], expected=403)
            call('retail_logout', 'POST', '/api/platform/customer/stores/'+store['slug']+'/logout', store, token=tokens[role])
        for path in ['/.env', '/vendor/autoload.php', '/bootstrap/app.php', '/storage/logs/laravel.log']:
            call('private_path_closed', 'GET', path, expected=(403, 404))
        report['complete'] = True
    finally:
        args.output.write_text(json.dumps(report, indent=2), encoding='utf-8')
    print(json.dumps({'complete': True, 'https_checks': len(report['checks']), 'synthetic_only': True}))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps({'error': 'https_verification_failed', 'type': type(error).__name__}))
        sys.exit(2)
