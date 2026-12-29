"""Read-only collection tests for landing_admin.py and catalog.sql."""
import html, re, sys, urllib.request as http, urllib.parse as url, urllib.error as error
import xml.etree.ElementTree as xml
import time, statistics
port, lang = sys.argv[1:3]
seo = '--seo' in sys.argv
pretty = '--pretty' in sys.argv
base = 'http://localhost:'+str(int(port))+'/'
route = 'extension/ocn_filters/module/landing'
class Local(http.HTTPRedirectHandler):
    def redirect_request(self,req,fp,code,msg,headers,newurl):
        assert newurl.startswith(base),newurl
        redirects.append(code)
        return super().redirect_request(req,fp,code,msg,headers,newurl.replace('localhost','127.0.0.1'))
op=http.build_opener(Local(),http.ProxyHandler({}))
redirects=[]
def read(link,status=200):
    assert link.startswith(base),link
    redirects.clear()
    try:
        with op.open(link.replace('localhost','127.0.0.1'),timeout=90) as r:
            body=r.read().decode()
            assert status==200,(link,status,r.status)
            return body, r.headers.get('X-Robots-Tag','')
    except error.HTTPError as e:
        assert e.code==status,(link,e.code,e.read()[:150])
        return '', ''
def link(route_name,**args):
    return base+'index.php?route='+route_name+'&language='+lang+'&'+url.urlencode(args)
def ids(body):
    return [int(v) for v in re.findall(r'name="product_id"\s+value="(\d+)"',body)]
def canonical(body):
    links=re.findall(r'<link[^>]+rel="canonical"[^>]*>',body)
    assert len(links)==1,links
    return html.unescape(re.search(r'href="([^"]+)"',links[0])[1])
def noindex(body,header):
    return 'noindex' in header or bool(re.search(r'<meta[^>]+robots[^>]*noindex',body,re.I))
def links(body):
    return [html.unescape(v) for v in re.findall('href="([^"]+)"',body)]
def sitemap():
    result=xml.fromstring(read(link(route+'.sitemap'))[0])
    return [item.text for item in result.findall('.//{*}loc')]
expected=[10000+i for i in range(1,1501) if i%12==0 and i%5]
if '--hidden' in sys.argv:
    read(link(route,oc_pick='red-shirts'),404)
    assert not sitemap()
    print(port,'PASS disabled')
    sys.exit()
if '--private' in sys.argv:
    body,header=read(link(route,oc_pick='red-shirts'))
    assert 'name="ocf_min"' not in body and ids(body)==expected[:10]
    print(port,'PASS hidden prices')
    sys.exit()
if '--empty' in sys.argv:
    body,header=read(link(route,oc_pick='red-shirts'))
    assert 'data-total>0<' in body and not ids(body) and noindex(body,header)
    assert canonical(body) in sitemap()
    print(port,'PASS zero stock')
    sys.exit()
items=sitemap()
assert len(items)>=2 and all('red-other' not in v and 'red-old' not in v for v in items),items
target=next(v for v in items if 'red-shirts' in v)
assert ('/picks/red-shirts' in target)==pretty,(port,target)
print(port,target,flush=True)
if '--speed' in sys.argv:
    times=[]
    for _ in range(31):
        start=time.perf_counter()
        body,headers=read(target)
        times.append((time.perf_counter()-start)*1000)
        assert ids(body)==expected[:len(ids(body))] and 'data-total>100<' in body
    print(port,'landing median p95',round(statistics.median(times[1:]),1),round(sorted(times[1:])[28],1))
    sys.exit()
body,header=read(target)
assert not noindex(body,header),(header,body[:250])
assert '<title>Red &amp; cotton</title>' in body and 'content="Season &amp; colour"' in body and 'Only red items' in body and 'palm_logo' in body,body[:230]
assert re.search('<h1[^>]*>Red shirts</h1>',body)
assert canonical(body)==target and 'data-total>100<' in body,canonical(body)
step=len(ids(body))
assert 0<step<=100
for start in range(0,len(expected),step):
    n=start//step+1
    if n>1:
        href=next(v for v in links(body) if 'red-shirts' in v and url.parse_qs(url.urlsplit(v).query).get('page')==[str(n)])
        body,header=read(href)
        assert canonical(body)==href and 'Only red items' not in body and not noindex(body,header),(href,canonical(body),header)
    assert ids(body)==expected[start:start+step],(n,ids(body),expected[start:start+step])
print(port,'order',len(expected),'page size',step,flush=True)
read(link(route,oc_pick='red-shirts',page=777),404)
body,header=read(target.replace('red-shirts','red-old'))
assert 301 in redirects and canonical(body)==target,(redirects,canonical(body))
body,header=read(target.replace('red-shirts','empty-set'))
assert noindex(body,header) and not ids(body) and 'data-total>0<' in body
body,header=read(target+('&' if '?' in target else '?')+'ocf_max=20')
assert noindex(body,header) and ids(body)==[10012,10024,10036],(header,ids(body))
first=link('product/category',path='8001_8002')
body,header=read(first)
assert target in links(body) and 'ocf-tiles' in body
for query in ['ocf_brand=8101&ocf_stock=1&ocf_o804=8201','ocf_o804=8201&ocf_stock=1&ocf_brand=8101']:
    body,header=read(first+'&'+query)
    assert noindex(body,header) and ids(body)==expected[:step]
    assert canonical(body)==canonical(read(first)[0])
for product,match in [(10012,True),(10013,False)]:
    html_card=read(link('product/product',product_id=product))[0]
    assert (target in links(html_card))==match,(product,match)
if seo:
    idx=xml.fromstring(read(link('extension/ocn_seo/other/sitemap'))[0])
    assert any('landing.sitemap' in e.text for e in idx.findall('.//{*}loc')),xml.tostring(idx)[:300]
print(port,'PASS',seo,pretty,flush=True)
