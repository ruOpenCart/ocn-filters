"""Exercise manual SEO collections on disposable stores only."""
import http.cookiejar as cookies, urllib.request as req, urllib.parse as url, html, json, re
import os, sys
if os.environ.get("OCF_DISPOSABLE") != "1":
    raise SystemExit("Only for a disposable extended.sql store")
b='http://127.0.0.1:'+str(int(sys.argv[1]))+'/admin/index.php?route='
op=req.build_opener(req.ProxyHandler({}),req.HTTPCookieProcessor(cookies.CookieJar()))
def go(path,data=None):
    try:
        return op.open(b+path,url.urlencode(data).encode() if data else None,timeout=90).read().decode()
    except Exception as e:
        raise RuntimeError(type(e).__name__) from None
token=re.search('login_token=([a-zA-Z0-9]+)',go('common/login'))[1]
login=json.loads(go('common/login.login&login_token='+token,dict(username=os.environ['OCF_USER'],password=os.environ['OCF_PASS'])))
user=re.search('user_token=([a-zA-Z0-9]+)',login['redirect'])[1]

route='extension/ocn_filters/module/filters'

port=int(sys.argv[1])
lang=sys.argv[2]
lid=2 if lang=='ru-ru' else 1
base='http://127.0.0.1:'+str(port)+'/index.php?route=extension/ocn_filters/module/landing&language='+lang+'&oc_pick='
def edit():
    data=go(route+'.collections&user_token='+user)
    assert 'id="ocf-list"' in data,len(data)
    revision=re.search(r'data-revision="(\w+)"',data)[1]
    pages={key:dict(slug=slug,live=live=='1') for key,slug,live in re.findall(r'data-id="(\w+)" data-slug="([^"]+)" data-live="([01])"',data)}
    return revision,pages
def send(action,key='',**values):
    return json.loads(go(route+'.collection&user_token='+user,dict(values,revision=rev,operation=action,id=key)))
def hidden(slug):
    try:
        op.open(base+slug)
        raise AssertionError('guest accessible')
    except req.HTTPError as e:
        assert e.code==404,e.code
rev,pages=edit()
record=dict(slug='red-old',language=lid,category=8002,title='Red & cotton',h1='Red shirts',meta='Season & colour',body='Only red items',popular=1,
    image='catalog/demo/palm_logo.jpg',source='index.php?route=product/category&path=8001_8002&ocf_o804=8201&ocf_stock=1&ocf_brand=8101')
if __name__ == '__main__':
    if not pages:
        assert 'error' in send('publish')
        assert 'error' in send('save',**dict(record,source='ocf_brand=bad'))
        assert 'error' in send('save',**dict(record,slug=lang))
        result=send('save',**record)
        assert result.get('success'),result
        assert 'error' in send('save',**record)
        rev,pages=edit()
        key=next(iter(pages))
        hidden('red-old')
        assert 'error' in send('save',**dict(record,slug='another-page',source='ocf_brand=8101&ocf_stock=1&ocf_o804=8201'))
        assert send('publish',key).get('success')
        rev,pages=edit()
        assert send('save',key,**dict(record,slug='red-shirts')).get('success')
        hidden('red-shirts')
        rev,pages=edit()
        assert send('publish',key).get('success')
        rev,pages=edit()
        assert send('withdraw',key).get('success')
        hidden('red-shirts')
        rev,pages=edit()
        assert send('publish',key).get('success')
        rev,pages=edit()
        assert 'error' in send('save',**dict(record,source='ocf_brand=8102',slug='red-old'))
        assert send('save',**dict(record,slug='empty-set',h1='Empty',source='ocf_o804=8202&ocf_f801=811')).get('success')
        rev,pages=edit()
        assert send('publish',next(k for k,v in pages.items() if v['slug']=='empty-set')).get('success')
        rev,pages=edit()
    assert len(pages)>=2 and all(v['live'] for v in pages.values())
    print(port,'PASS admin',len(pages))
    if '--languages' in sys.argv:
        other='en-gb' if lid==2 else 'ru-ru'
        alt=base.replace('language='+lang,'language='+other)
        for slug,language,source in [('red-other',3-lid,record['source']),('price-edge',lid,'ocf_max=18&ocf_o804=8201&ocf_stock=1&ocf_brand=8101')]:
            if not any(p['slug']==slug for p in pages.values()):
                assert send('save',**dict(record,language=language,slug=slug,source=source)).get('success')
                rev,pages=edit()
                key=next(k for k,v in pages.items() if v['slug']==slug)
                assert send('publish',key).get('success')
                rev,pages=edit()
        hidden('red-other')
        assert b'data-total>100<' in op.open(alt+'red-other').read()
        def products():
            return re.findall(rb'name="product_id"\s+value="(\d+)"',op.open(base+'price-edge').read())
        assert products()==[b'10012',b'10024',b'10036']
        result=op.open(base.split('extension/')[0]+'common/currency.save&language='+lang,url.urlencode({'code':'USD' if lid==2 else 'EUR'}).encode())
        assert 'error' not in json.load(result)
        assert products()==[b'10012',b'10024',b'10036']
        print(port,'PASS second language and currency')
