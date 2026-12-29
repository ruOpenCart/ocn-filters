"""Disposable standard profile only. Compare 1.21 with and without dependencies, in ABBA order."""
import html, json, re, sys, statistics, time
from http.cookiejar import CookieJar
from urllib.request import build_opener, ProxyHandler, HTTPCookieProcessor
from landing_admin import port, lang, go, route, user, base

def read():
    page=go(route+'&user_token='+user)
    assert 'data-parser' in page and 'value="a806"' in page and 'data-prop="days"' in page, 'editor missing'
    page=page.split('id="form-module"',1)[1]
    def val(key):
        return html.unescape(re.search('name="'+key+'" value="([^"]*)"',page)[1])
    return val('revision'),json.loads(val('profiles'))
def save(profiles,rev,review=''):
    settings={'module_filters_'+k:'1' for k in 'status price stock brand options attributes native offers counts'.split()}
    settings.update({'module_filters_'+k:'0' for k in 'category warehouse fresh rating reviews tag weight length width height'.split()})
    return json.loads(go(route+'.save&user_token='+user,dict(settings,revision=rev,profiles=json.dumps(profiles),review=review)))


rev,old=read()
assert 'c8002' not in old
for invalid in ['o804','name','brand;stock']:
    assert 'error' in save(dict(old,c8002={'o804.requires':invalid}),rev)
target=dict(old,c8002={'o804.requires':'brand','f801.requires':'o804'})
shop=build_opener(ProxyHandler({}),HTTPCookieProcessor(CookieJar()))
page=base.split('extension/')[0]+'product/category&language='+lang+'&path=8001_8002&sort=p.model&order=DESC&limit=10'
query='&ocf_brand=8101&ocf_stock=1&ocf_o804=8201'
expected=[10000+i for i in range(1500,0,-1) if i%12==0 and i%5][:10]
samples={(mode,active):[] for mode in ['page','preview'] for active in [0,1]}
try:
    for active in [0,1,1,0]:
        desired=target if active else old
        revision,current=read()
        if current!=desired:
            assert 'success' in save(desired,revision)
        for mode in ['page','preview']:
            for i in range(11):
                start=time.perf_counter()
                data=shop.open((page if mode=='page' else preview)+query,timeout=90).read().decode()
                if i: samples[mode,active].append((time.perf_counter()-start)*1000)
                if mode=='page':
                    assert ('data-requires="brand"' in data)==bool(active)
                    assert '<b data-total>100</b>' in data
                    assert list(map(int,re.findall(r'name="product_id"\s+value="(\d+)"',data)))==expected
                    preview=html.unescape(re.search('data-preview="([^"]+)"',data)[1]).replace('localhost','127.0.0.1')
                    assert preview.startswith(base.split('index.php')[0])
                else:
                    result=json.loads(data)
                    assert result['total']==100 and result['counts']['ocf_o804[]:8201']==100
    for key,values in samples.items():
        print(port,*key,round(statistics.median(values),1),len(values))
finally:
    revision,current=read()
    if current!=old:
        assert 'success' in save(old,revision)
    assert read()[1]==old
