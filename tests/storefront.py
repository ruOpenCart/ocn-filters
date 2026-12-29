"""Read-only checks against the disposable catalog.sql fixture. Standard Python 3."""
import hashlib
import html
from http.cookiejar import CookieJar
import json
import re
import sys
import urllib.parse as url
import urllib.request as http
from concurrent.futures import ThreadPoolExecutor

origin = 'http://localhost:' + str(int(sys.argv[1])) + '/'
base = origin.replace('localhost', '127.0.0.1')
lang = sys.argv[2]
cases = []


def case(name, filters, predicate, route='category', limit=100, **extra):
    params = dict(route='product/' + route, language=lang, sort='p.model', order='DESC', limit=limit)
    if route == 'category':
        params['path'] = '8001_8002'
    params.update(extra)
    params.update({'ocf_' + k: v for k, v in filters.items()})
    cases.append((name, params, [i+10000 for i in range(1500, 0, -1) if predicate(i)]))


brand = dict(brand=8101)
stock = dict(**brand, stock=1)
case('brand', brand, lambda i: i % 3 == 0)
case('stock', stock, lambda i: i % 3 == 0 and i % 5, limit=10)
case('colour', dict(**stock, o804=8201), lambda i: i % 3 == 0 and i % 5 and i % 4 == 0)
case('OR-AND', dict(brand='8101,8102', f801='811,812', f802=821, o804='8202,8203'),
     lambda i: i % 3 != 2 and i % 8 < 4 and i % 4 in (1, 2))
case('attribute', dict(a805=hashlib.sha256(b'silk').hexdigest()[:16], f801=812), lambda i: i % 7 == 0 and i % 2)
case('price-deal', dict(min='60,0', max=30, deal=1), lambda i: i % 6 == 0 and 60 <= i <= 120)
case('empty', dict(f801=811, o804=8202), lambda i: False)
# Full ordered listings for the initial and both resulting URLs in rapid.cjs.
case('parent-initial', dict(o804=8201, f801=811), lambda i: i % 4 == 0)
case('parent-pruned', dict(o804=8202), lambda i: i % 4 == 1)
case('parent-kept', dict(o804=8203, f801=811), lambda i: i % 4 == 2)
case('hidden', dict(f801=812), lambda i: i <= 40, path='8001_8003')
case('search', stock, lambda i: i % 11 == 0 and i % 3 == 0 and i % 5, 'search', search='ocftag')
case('manufacturer', dict(f801=812), lambda i: i % 3 == 1 and i % 2, 'manufacturer.info', manufacturer_id=8102)
case('manufacturer-reset', {}, lambda i: i % 3 == 1, 'manufacturer.info', manufacturer_id=8102)
case('special', dict(stock=1, max=100, brand=8101), lambda i: i % 6 == 0 and i % 5 and i <= 200, 'special')
case('invalid-deal', dict(deal=2, max=30), lambda i: (i if i % 6 else i / 2) <= 30)


if '--gaps' in sys.argv:
    cases.clear()
    for runs in (8, 9):
        path = str(8086 + runs)
        excluded = {12, 24, 36, 48, 72, 84, 96}
        if runs == 9:
            excluded.add(108)
        case(f'runs-{runs}', dict(**stock, o804=8201),
             lambda i: i not in excluded and i % 12 == 0 and i % 5, limit=25, path=path)
        case(f'pair-{runs}', dict(brand='8101,8102', o804='8201,8202', max=150),
             lambda i: i not in excluded and i % 3 != 2 and i % 4 in (0, 1)
             and (i / 2 if i % 6 == 0 else i) <= 150, path=path)
        case(f'absent-{runs}', dict(**stock, o804=8201, min=6, max=6),
             lambda i: False, path=path)


def require(value, message):
    if not value:
        raise ValueError(message)


def check(item):
    name, params, expected = item
    client = http.build_opener(http.ProxyHandler({}), http.HTTPCookieProcessor(CookieJar()))
    pages = max(1, (len(expected) + params['limit'] - 1) // params['limit'])
    for page in range(1, pages + 1):
        link = base + 'index.php?' + url.urlencode(dict(params, page=page))
        with client.open(link, timeout=90) as response:
            body = response.read().decode()
        total = re.search(r'<b data-total>(\d+)</b>', body)
        require(total, f'{name} page {page} missing filter ({len(body)} bytes) ' + (body[:160] if body.startswith('Error:') else ''))
        require(int(total[1]) == len(expected), f'{name} total {total[1]} expected {len(expected)}')
        ids = list(map(int, re.findall(r'name="product_id"\s+value="(\d+)"', body)))
        start = (page - 1) * params['limit']
        wanted = expected[start:start + params['limit']]
        require(ids == wanted, f'{name} page {page} IDs {len(ids)} {ids[:5]} expected {len(wanted)} {wanted[:5]}')
        if name == 'hidden':
            require('name="ocf_f801[]"' not in body, 'hidden group visible')
        if name.startswith('runs-') and page == 1:
            preview = html.unescape(re.search('data-preview="([^"]+)"', body)[1]).replace(origin, base)
            require(preview.startswith(base), 'unexpected preview host')
            with client.open(preview + '&ocf_brand=8101&ocf_stock=1&ocf_o804=8201', timeout=90) as response:
                data = json.load(response)
            require(data['total'] == len(expected) and data['counts']['ocf_o804[]:8201'] == len(expected)
                    and data['counts']['ocf_o804[]:8202'] == 100, 'gap counters')
        if name == 'stock' and page == 1:
            label = 'OCF RU' if lang == 'ru-ru' else 'OCF shades'
            groups = re.findall('class="ocf-group" data-group="([^"]+)"[^>]* role="group" aria-label="([^"]+)"', body)
            if '--dependencies' in sys.argv:
                parent = 'Производитель' if lang == 'ru-ru' else 'Brand'
                require(groups[:2] == [('brand', parent), ('o804', label)], 'dependency order '+str(groups[:2]))
                require(groups.index(('o804', label)) < next(i for i, g in enumerate(groups) if g[0]=='f801'), 'chain order')
            else:
                require(groups[0] == ('o804', label), 'label/order')
            preview = html.unescape(re.search('data-preview="([^"]+)"', body)[1])
            preview = preview.replace(origin, base)
            require(preview.startswith(base), 'unexpected preview host')
            with client.open(preview + '&ocf_brand=8101&ocf_stock=1&ocf_o804=8201', timeout=90) as result:
                counts = json.load(result)
            require(counts['total'] == 100 and all(counts['counts'][f'ocf_o804[]:{k}'] == 100 for k in range(8201,8205)), 'preview counters')
        if page < pages:
            links = [url.parse_qs(url.urlsplit(html.unescape(s)).query) for s in re.findall('href="([^"]+)"', body)]
            require(any(q.get('page') == [str(page+1)] and all(q.get(k) == [str(v)] for k,v in params.items()
                    if k.startswith('ocf_')) for q in links), f'{name} missing next page {page+1}')
    print(f'OK {name} {len(expected)} products {pages} pages', flush=True)
    return pages


def run(item):
    try:
        return check(item)
    except Exception as error:
        print('FAIL', item[0], str(error)[:250], flush=True)
        return 0


with ThreadPoolExecutor(max_workers=3) as executor:
    results = list(executor.map(run, cases))
print(f'{lang}: {sum(bool(r) for r in results)}/{len(results)} cases {sum(results)} pages')
sys.exit(0 if all(results) else 1)
