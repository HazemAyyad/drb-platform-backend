"""Live denial checks using only new synthetic sessions; never registers a token."""
import argparse,json,ssl,time,urllib.request,urllib.error,uuid
from pathlib import Path

DOMAIN='retail-platform.dr-bike.shop'
SHOPS=[('doctor_bike_preview','store-a','11111111-1111-4111-8111-111111111111'),
       ('altamayoz_preview','altamayoz','33333333-3333-4333-8333-333333333333')]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs):return None


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--access',type=Path,required=True)
    parser.add_argument('--output',type=Path,required=True)
    args=parser.parse_args()
    access=json.loads(args.access.read_text(encoding='utf-8-sig'))
    if access['domain']!=DOMAIN:raise ValueError('access_scope_mismatch')
    opener=urllib.request.build_opener(NoRedirect(),urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    checks=[]
    def call(label,path,store,body,token=None,expected=(200,)):
        headers={'Accept':'application/json','Content-Type':'application/json','X-Store-ID':store}
        if token:headers['Authorization']='Bearer '+token
        req=urllib.request.Request('https://'+DOMAIN+path,data=json.dumps(body).encode(),headers=headers,method='POST')
        time.sleep(.3)
        try:r=opener.open(req,timeout=30)
        except urllib.error.HTTPError as error:r=error
        with r:status=r.status;data=json.loads(r.read())
        checks.append(dict(check=label,status=status,passed=status in expected))
        args.output.write_text(json.dumps(dict(domain=DOMAIN,checks=checks),indent=2),encoding='utf-8')
        if status not in expected:raise ValueError('unexpected_status:'+label)
        return data
    for index,(role,slug,uid) in enumerate(SHOPS):
        root='/api/platform/customer/stores/'+slug+'/'
        body=dict(installation_id=str(uuid.uuid4()),application_id='com.not.registered',platform='android',token='synthetic-not-a-device-'+str(uuid.uuid4()))
        call(slug+':unauthenticated_device_denied',root+'devices',uid,body,expected=(401,403))
        login=call(slug+':synthetic_login',root+'login',uid,access['customers'][role]['retail'])
        token=login['token']
        try:
            call(slug+':unknown_app_denied',root+'devices',uid,body,token,expected=(409,))
            other=SHOPS[1-index]
            call(slug+':foreign_store_session_denied','/api/platform/customer/stores/'+other[1]+'/devices',other[2],body,token,expected=(401,403))
        finally:
            call(slug+':end_qa_session',root+'logout',uid,{},token)
        call(slug+':logged_out_session_denied',root+'devices',uid,body,token,expected=(401,403))
    print(json.dumps(dict(complete=True,checks=len(checks),passed=all(c['passed'] for c in checks),registered_devices=0)))


if __name__=='__main__':main()
