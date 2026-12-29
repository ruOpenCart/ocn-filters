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
excluded = set()
if '--gaps' in sys.argv:
    assert '--extra' not in sys.argv
    page = page.replace('8001_8002', '8094')
    excluded = {12, 24, 36, 48, 72, 84, 96}
expected = [10000+i for i in range(1500, 0, -1) if i not in excluded and i % 12 == 0 and i % 5]
for mode in ('page', 'preview'):
    target = (page if mode == 'page' else preview) + selection
    assert target.startswith(base)
    samples = []
    phases = {}
    expected_metrics = {'source', 'match', 'panel'} if mode == 'page' else {'source', 'match'}
    for _ in range(31):
        start = time.perf_counter()
        with client.open(target, timeout=90) as response:
            data = response.read()
        samples.append((time.perf_counter()-start)*1000)
        timing = response.headers.get('Server-Timing', '')
        metrics = dict(re.findall(r'ocf-([a-z]+);dur=([0-9]+\.[0-9]{2})', timing))
        if '--timing' in sys.argv:
            assert set(metrics) == expected_metrics, timing
            for key, ms in metrics.items():
                phases.setdefault(key, []).append(float(ms))
            phases.setdefault('outside', []).append(samples[-1] - sum(map(float, metrics.values())))
        else:
            assert 'ocf-' not in timing, timing
        if mode == 'page':
            assert f'<b data-total>{len(expected)}</b>'.encode() in data, len(data)
            if '--extra' in sys.argv:
                assert all(('name="ocf_'+name).encode() in data for name in (
                    'weight_from','length_from','width_from','height_from','category','warehouse','reviews','rating','tag','fresh'))
            assert list(map(int, re.findall(rb'name="product_id"\s+value="(\d+)"', data))) == expected[:10]
            preview = html.unescape(re.search('data-preview="([^"]+)"', data.decode())[1]).replace(origin, base)
        else:
            result = json.loads(data)
            assert result['total'] == len(expected) and result['counts']['ocf_o804[]:8201'] == len(expected)
    print(port, mode, 'first median p95 ms bytes', *(round(n, 1) for n in (
        samples[0], statistics.median(samples[1:]), sorted(samples[1:])[28])), len(data), flush=True)
    for key, values in phases.items():
        print(port, mode, key, 'median p95 ms', round(statistics.median(values[1:]), 2),
              sorted(values[1:])[28], flush=True)
