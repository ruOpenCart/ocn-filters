"""Disposable stores only. Run seed on 1.19 after landing_admin.py --languages.
On the isolated fixture table set day=CURRENT_DATE - INTERVAL 8 DAY.
Run verify immediately after upgrading to 1.20, before storefront traffic.
"""
from landing_admin import go,route,user,port,lid,edit,hidden,pages
import json, sys
from landing_admin import base,lang,op

def api(**data):
    raw=go(route+'.batch&user_token='+user,data)
    try:
        return json.loads(raw)
    except ValueError:
        raise AssertionError(raw[:150]) from None


def visit(path,query):
    url=base.split('extension/')[0]+'product/category&language='+lang+'&path='+path+'&'+query
    return op.open(url).read()

pair='ocf_brand=8101&ocf_o804=8201'
if sys.argv[3]=='seed':
    assert api(kind='stats_toggle',enabled=1)['enabled']
    visit('8001_8002',pair)
    assert 1 in api(kind='stats')['report']['pairs'].values()
    print(port,'PASS 1.19 tracking enabled')
    sys.exit()

def report(category=0,days=30):
    result=api(kind='stats',category=category,days=days)
    assert result.get('enabled'),result
    return result['report']

assert report(-1)['hits']==1 and report(-1,7)['hits']==0
assert report(8002)['hits']==0
assert 'error' in api(kind='stats',category='invalid')
assert 'error' in api(kind='stats',days=31)
try:
    visit('8001_8002',pair)
    visit('8001_8002','ocf_o804=8202&ocf_f801=811')
    visit('8004','ocf_a806_from=1&ocf_a806_to=2')
    assert report(8002,1)['hits']==2 and report(8002,7)['misses']==1,report(8002)
    assert report(8004,14)['hits']==1 and report(8004)['popular']['a806']==1
    assert report()['hits']==4 and 2 in report()['pairs'].values(),report()
    assert report(0,7)['hits']==3
    labels=api(kind='stats')['labels']
    assert labels['brand']['8101'] and labels['o']['8201'] and labels['f']['811'],labels
    print(port,'PASS legacy and category reports, totals, dates, labels')
finally:
    assert not api(kind='stats_toggle',enabled=0)['enabled']
