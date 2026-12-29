"""Disposable stores only, after landing_admin.py --languages. Run with python -B."""
from landing_admin import go,route,user,port,lid,op,lang
import json, re, time

def api(**data):
    raw=go(route+'.batch&user_token='+user,data)
    try:
        return json.loads(raw)
    except ValueError:
        raise AssertionError(raw[:150]) from None

def preview(**data):
    result=api(**data)
    assert 'ticket' in result,result
    return result

def commit(count,**data):
    result=preview(**data)
    assert result['count']==count,result
    posted=dict(data,ticket=result['ticket'],ack=1)
    assert api(**posted).get('success'),data
    assert 'error' in api(**posted)
    return api(kind='history')['history'][0]

def undo(item,count):
    assert not item['undone']
    assert commit(count,kind='undo',undo=item['id'])['undone']
    assert 'error' in api(kind='undo',undo=item['id'])

def verify(added):
    url=f'http://127.0.0.1:{port}/index.php?route=product/category&language={lang}&path=8001_8002&sort=p.model&order=DESC&limit=100&ocf_f801=811&ocf_brand=8101&ocf_stock=1&ocf_max=40'
    body=op.open(url,timeout=60).read().decode()
    ids=list(map(int,re.findall(r'name="product_id"\s+value="(\d+)"',body)))
    expected=[10000+i for i in range(80,0,-1) if i%3==0 and i%5 and (i%2==0 or added and i<=40 and i%7==0)]
    assert ids==expected,(ids,expected)

scope=dict(map_category=8003,map_language=lid)
options=api(kind='map_options',**scope)
assert any(int(a['id'])==805 for a in options['attributes']),options
scope.update(map_group=801,map_attribute=805)
for k in scope:
    assert 'error' in api(kind='map_values',**dict(scope,**{k:'999999x'}))
values=api(kind='map_values',**scope)['values']
silk=next(v for v in values if v['name']=='Silk')
assert silk['count']==5,values
key=silk['key']
data=dict(scope,kind='map',**{key:811})
assert 'error' in api(**dict(data,**{key:821}))
assert 'error' in api(kind='map',**scope)
check=preview(**data)
assert check['count']==3 and len(check['rows'])==5,check
assert 'error' in api(**data,ticket=check['ticket'])
assert 'error' in api(**dict(data,**{key:812}),ticket=preview(**data)['ticket'],ack=1)
verify(False)
item=commit(3,**data)
try:
    verify(True)
    assert preview(**data)['count']==0
finally:
    undo(item,3)
verify(False)
start=time.perf_counter()
full=preview(**dict(data,map_category=8002))
assert full['count']==107,full['count']
print(port,'PASS assignment, storefront IDs, undo, 1500 products preview ms',round(1000*(time.perf_counter()-start)))
# Exercise multiple SQL chunks and verify that a repeated run skips old links.
cotton=next(v for v in values if v['name']=='Cotton')
both=dict(data,map_category=8002,**{cotton['key']:811})
item=commit(750,**both)
try:
    assert preview(**both)['count']==0
finally:
    undo(item,750)
assert preview(**both)['count']==750
verify(False)
print(port,'PASS 750 links added and reverted')
