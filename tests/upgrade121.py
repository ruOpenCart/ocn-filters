"""After landing_admin.py on a disposable 1.20 shop. Verify before other traffic."""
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
if sys.argv[3] in ('seed','enable'):
    assert api(kind='stats_toggle',enabled=1)['enabled']
if sys.argv[3]=='seed':
    visit('8001_8002',pair)
result=api(kind='stats',category=8002)
assert result['enabled'] and result['report']['hits']==1,result
if sys.argv[3]=='verify':
    assert not api(kind='stats_toggle',enabled=0)['enabled']
print(port,'PASS',sys.argv[3],'statistics')
