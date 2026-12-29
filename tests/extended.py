"""Read-only storefront assertions after extended.sql and the test profile."""
import hashlib
import html
import http.cookiejar
import json
import re
import sys
import urllib.parse
import urllib.request

port, lang = sys.argv[1:]
origin = f'http://localhost:{int(port)}/'
base = origin.replace('localhost', '127.0.0.1')
page = base + 'index.php?route=product/category&path=8004&sort=p.model&order=ASC&limit=25&language=' + lang
op = urllib.request.build_opener(urllib.request.ProxyHandler({}),
    urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def key(name):
    return hashlib.sha256(name.lower().encode()).hexdigest()[:16]


cases = [
    ({}, list(range(1, 13))),
    (dict(o804=8201, o806=8302), []),
    (dict(o804=8201, o806=8301), [1]),
    (dict(o804=8202, o806=8302, stock=1), [1]),
    (dict(o804='8201,8202', stock=1), [1]),
    (dict(category=8005, fresh=1, warehouse=6), [2,4]),
    (dict(rating=4, reviews=1), [3]),
    (dict(tag=key('linen'), reviews=1), [3,9]),
    (dict(weight_from=2, weight_to=5, length_from=3, width_to=8, height_to=12), [3,4]),
    (dict(a806_from='1,5', a806_to='1.5'), [1,2]),
    (dict(a806_from=6, a806_to=4), [4,5,6]),
    (dict(a806_from=1, a806_to=999), [1,2,*range(4,13)]),
    (dict(a807=key('хлопок')), [1,2]),
    (dict(a807=key('лён'), o806=8301), [1]),
    (dict(a808=key('42'), tag=key('linen')), [3]),
    (dict(o806='8301,8302', o804=8202), []),
    (dict(o804=99999), []),
]
for i, (filters, wanted) in enumerate(cases):
    args = urllib.parse.urlencode({'ocf_'+k:v for k,v in filters.items()})
    body = op.open(page+'&'+args, timeout=60).read().decode()
    ids = [int(n)-20000 for n in re.findall(r'name="product_id"\s+value="(\d+)"',body)]
    total = re.search(r'<b data-total>(\d+)</b>',body)
    assert total and int(total[1]) == len(wanted) and ids == wanted, (i,filters,ids,len(body),body[:100])
    if not i:
        assert 'name="ocf_weight_from"' in body and 'name="ocf_a806_to"' in body
        values = re.findall(r'name="ocf_a808\[\]"[^>]*><span>(\d+)</span>',body)
        assert values[:4] == ['64','42','8','10'],values
        assert 'palm_logo' in body and 'type="radio" name="ocf_o806[]"' in body
    if not wanted:
        assert 'class="ocf-chips"' in body and ' checked' in body
    preview = html.unescape(re.search('data-preview="([^"]+)"',body)[1]).replace(origin, base)
    assert preview.startswith(base)
    result = json.load(op.open(preview+'&'+args, timeout=60))
    assert result['total'] == len(wanted), (i,result)
    if i == 1:
        assert result['counts']['ocf_o806[]:8302'] == 0
        assert result['counts']['ocf_o806[]:8301'] == 1
        assert result['counts']['ocf_o804[]:8202'] == 1
    print(port, i, len(ids), flush=True)
print(port, 'PASS', len(cases), 'HTML + JSON')
