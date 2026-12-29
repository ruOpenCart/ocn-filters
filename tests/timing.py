"""python timing.py PORT LANGUAGE against catalog.sql. No external requests."""
import html
import http.cookiejar
import json
import re
import statistics
import sys
import time
import urllib.request

port, language = sys.argv[1:3]
base = f'http://localhost:{int(port)}/'
origin = base
base = origin.replace('localhost', '127.0.0.1')
client = urllib.request.build_opener(urllib.request.ProxyHandler({}),
    urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
page = base + 'index.php?route=product/category&language=' + language + '&path=8001_8002&sort=p.model&order=DESC&limit=10'
if '--extra' in sys.argv:
    page = page.replace('8001_8002', '8006')
selection = '&ocf_brand=8101&ocf_stock=1&ocf_o804=8201'
expected = [10000+i for i in range(1500, 0, -1) if i % 12 == 0 and i % 5][:10]
for mode in ('page', 'preview'):
    target = (page if mode == 'page' else preview) + selection
    assert target.startswith(base)
    samples = []
    for _ in range(31):
        start = time.perf_counter()
        with client.open(target, timeout=90) as response:
            data = response.read()
        samples.append((time.perf_counter()-start)*1000)
        if mode == 'page':
            assert re.search(rb'<b data-total>100</b>', data), len(data)
            if '--extra' in sys.argv:
                assert all(('name="ocf_'+name).encode() in data for name in (
                    'weight_from','length_from','width_from','height_from','category','warehouse','reviews','rating','tag','fresh'))
            assert list(map(int, re.findall(rb'name="product_id"\s+value="(\d+)"', data))) == expected
            preview = html.unescape(re.search('data-preview="([^"]+)"', data.decode())[1]).replace(origin, base)
        else:
            result = json.loads(data)
            assert result['total'] == 100 and result['counts']['ocf_o804[]:8201'] == 100
    print(port, mode, 'first median p95 ms bytes', *(round(n, 1) for n in (
        samples[0], statistics.median(samples[1:]), sorted(samples[1:])[28])), len(data), flush=True)
