"""Integration checks against integration.sql. Python 3, localhost only."""
import html
import http.cookiejar
import json
import re
import sys
import urllib.error
import urllib.parse as url
import urllib.request as httpreq

port,lang = sys.argv[1:3]
base = f'http://127.0.0.1:{int(port)}/'
origin = base.replace('127.0.0.1','localhost')
op = httpreq.build_opener(httpreq.ProxyHandler({}),httpreq.HTTPCookieProcessor(http.cookiejar.CookieJar()))
promo = 'extension/ocn_promotions/module/promotions.info'
sku = dict(route='product/search',search='NEEDLE',category_id=8003,sort='p.model',order='DESC',limit=10)
category = dict(route='product/category',path='8001_8003',sort='p.model',order='DESC',limit=10)
campaign = dict(route=promo,module_id=8014)
offers = [24,6,18,12,42]
pages = 0

def read(link):
    link = html.unescape(link).replace(origin,base)
    assert link.startswith(base),link[:90]
    with op.open(link,timeout=90) as response:
        return response.read().decode()

def page(params):
    return base+'index.php?'+url.urlencode(dict(params,language=lang))

def ids(body):
    return [int(i)-10000 for i in re.findall(r'name="product_id"\s+value="(\d+)"',body)]

def check(source,want,**values):
    global pages
    args = {'ocf_'+k:v for k,v in values.items()}
    target = page(dict(source,**args))
    step = source.get('limit',100)
    for start in range(0,max(1,len(want)),step):
        body = read(target)
        total = re.search(r'<b data-total>(\d+)</b>',body)
        assert total and int(total[1])==len(want) and ids(body)==want[start:start+step], (target,ids(body),want,len(body),body[:120])
        if start==0:
            reset = re.search('class="ocf-reset" href="([^"]+)"',body)[1]
            params = url.parse_qs(url.urlsplit(html.unescape(reset)).query)
            assert all(params.get(k)==[str(v)] for k,v in source.items()) and not any(k.startswith('ocf_') for k in params),params
            preview = re.search('data-preview="([^"]+)"',body)[1]
            result = json.loads(read(preview+'&'+url.urlencode(args)))
            assert result['total']==len(want),(target,result)
            if source==campaign and values==dict(o804=8201):
                assert result['counts']['ocf_o804[]:8203']==(3 if want else 1),result
        pages += 1
        if start+step<len(want):
            next_page = str(start//step+2)
            targets = [html.unescape(h) for h in re.findall('href="([^"]+)"',body)]
            target = next(h for h in targets if url.parse_qs(url.urlsplit(h).query).get('page')==[next_page])
            params = url.parse_qs(url.urlsplit(target).query)
            assert all(params.get(k)==[str(v)] for k,v in dict(source,**args).items() if k!='route'),params
    print(port,source['route'],values,len(want),flush=True)

series = range(40,0,-1)
if '--buyers' in sys.argv:
    import os
    assert os.environ.get('OCF_DISPOSABLE')=='1'
    for group in [1,2]:
        op=httpreq.build_opener(httpreq.ProxyHandler({}),httpreq.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        token=re.search(r'login_token=(\w+)',read(page(dict(route='account/login'))))[1]
        body=url.urlencode(dict(email=f'filters{group}@example.invalid',password=os.environ['OCF_BUYER'])).encode()
        response=json.load(op.open(page(dict(route='account/login.login',login_token=token)),body,timeout=60))
        assert 'customer_token=' in response.get('redirect',''),list(response)
        check(campaign,[24,12] if group==1 else [],o804=8201)
        check(campaign,offers if group==1 else [2],stock=1)
        check(sku,[i for i in series if i%3==0],brand=8101)
    print(port,'PASS customers 1 and 2')
    sys.exit()
if '--group' in sys.argv:
    check(campaign,[2],stock=1)
    sys.exit()
if '--speed' in sys.argv:
    import statistics, time
    for params,filters,want in [(sku,dict(ocf_brand=8101),[i for i in series if i%3==0]),
                                (campaign,dict(ocf_o804=8201),[24,12])]:
        target = page(dict(params,**filters))
        for mode in ['HTML','JSON']:
            times = []
            for _ in range(31):
                start = time.perf_counter()
                body = read(target)
                times.append((time.perf_counter()-start)*1000)
                if mode=='HTML':
                    assert ids(body)==want[:10]
                else:
                    assert json.loads(body)['total']==len(want)
            print(port,params['route'],mode,'median p95',round(statistics.median(times[1:]),1),round(sorted(times[1:])[28],1),flush=True)
            if mode=='HTML':
                target = re.search('data-preview="([^"]+)"',body)[1]+'&'+url.urlencode(filters)
    sys.exit()
if '--off' in sys.argv:
    assert 'data-ocf ' not in read(page(sku))
    check(dict(sku,search='ABC-NEEDLE'),[i for i in series if i%3==0],brand=8101)
    check(category,[i for i in series if i%4==0],o804=8201)
    sys.exit()
check(campaign,offers)
check(campaign,[24,12],o804=8201)
check(campaign,[6,18],o804=8203,max=10)
check(campaign,[],brand=8102)
for n in range(8015,8019):
    try:
        read(page(dict(campaign,module_id=n,ocf_stock=1)))
        raise AssertionError(n)
    except urllib.error.HTTPError as error:
        assert error.code==404 and b'data-ocf ' not in error.read()
check(sku,list(series))
check(sku,[i for i in series if i%3==0],brand=8101)
check(sku,[i for i in series if i%3==0 and i%5 and i%4==0],brand=8101,stock=1,o804=8201)
check(dict(sku,category_id=8001,sub_category=1),[i for i in range(60,0,-1) if i%4==0],o804=8201)
check(dict(category,filter='811,821'),[i for i in series if i%2==0 and i%8<4])
check(dict(category,filter='811,821'),[i for i in series if i%2==0 and i%8<4 and i%5],stock=1)
if '--theme' in sys.argv:
    check(dict(category,filter='811,812,821'),[i for i in series if i%8<4 and i%3==0],brand=8101)
print(port,'PASS',pages,'pages and four rejected campaigns')
