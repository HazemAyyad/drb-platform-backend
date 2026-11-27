"""Read/authorization denials on retail staging with an invalid legacy token.

No original credentials, database access or subscriptions to original channels.
"""
import argparse,json,ssl,urllib.request,urllib.error
from pathlib import Path
from verify_push_https import DOMAIN,NoRedirect

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output',required=True,type=Path)
    args=parser.parse_args()
    store='11111111-1111-4111-8111-111111111111'
    opener=urllib.request.build_opener(NoRedirect(),urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    checks=[]
    for label,path,body in [
        ('legacy_inbox_closed','/api/support/conversations',None),
        ('legacy_broadcast_authorization_closed','/api/broadcasting/auth',dict(channel_name='private-support.inbox',socket_id='1.2')),
        ('legacy_token_cannot_read_new_inbox','/api/platform-support/conversations',None),
        ('legacy_token_cannot_authorize_new_channel','/api/platform-realtime/auth',dict(channel_name='private-rp-v1-staging-'+store+'-admin-'+'0'*32,socket_id='1.2')),
    ]:
        request=urllib.request.Request('https://'+DOMAIN+path,data=json.dumps(body).encode() if body is not None else None,
            headers={'Accept':'application/json','Content-Type':'application/json','X-Store-ID':store,'Authorization':'Bearer 1|synthetic-invalid-legacy-token'},
            method='POST' if body is not None else 'GET')
        try:response=opener.open(request,timeout=30)
        except urllib.error.HTTPError as error:response=error
        with response:status=response.status;response.read(65536)
        checks.append(dict(check=label,status=status,passed=status in (401,403,404,503)))
    report=dict(domain=DOMAIN,checks=checks,passed=all(row['passed'] for row in checks),messages_created=0,original_credentials_used=False)
    args.output.write_text(json.dumps(report,indent=2),encoding='utf-8')
    print(json.dumps(report))
    if not report['passed']:raise SystemExit(3)

if __name__=='__main__':main()
