"""Disposable stores only, after landing_admin.py --languages. Run with python -B."""
from landing_admin import go,route,user,port,lid,edit,hidden,pages
import json, re, sys, time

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

assert len(pages)==4
start=time.perf_counter()
diag=api(kind='inspect')
assert len(diag.get('ids',[]))==4,diag
for key,page in pages.items():
    result=api(kind='inspect',page=key)
    assert 'rows' in result,result
    issues={r[0] for r in result['rows']}
    assert ('batch_empty' in issues)==(page['slug']=='empty-set'),result
    if page['slug']=='red-shirts':
        assert 'batch_duplicate' in issues and '100/1500' in str(result),result
    if page['slug']=='price-edge':
        assert '3/1500' in str(result),result
print(port,'PASS diagnostics ms',round(1000*(time.perf_counter()-start)),flush=True)
base=api(kind='export')['csv']
assert 'red-shirts' in base and 'Red & cotton' in base
assert preview(kind='import',csv=base)['count']==0
template=dict(kind='generate',category=8002,language=lid,limit=4,axes='ocf_brand=8101:A,8102:B\nocf_o804=8201:Red,8202:Blue',
              slug='test-{id}',title='Title {name}',h1='{name}',meta='Meta {name}',body='Body {id}')
assert 'error' in api(**dict(template,limit=3))
assert 'error' in api(**dict(template,limit=51))
assert 'error' in api(kind='import',csv='wrong;header\na;b')
assert 'error' in api(kind='assign',csv='product_id;filter_id\n'+'10001;811\n'*51)
assert 'error' in json.loads(go(route+'.batch&store_id=98765&user_token='+user,dict(kind='export')))
check=preview(**template)
assert check['count']==4 and edit()[1]==pages,check
assert 'error' in api(**dict(template,title='changed',ticket=check['ticket'],ack=1))
assert 'error' in api(**dict(template,ticket=preview(**template)['ticket']))
item=commit(4,**template)
added=edit()[1]
assert len(added)==8 and all(not p['live'] for k,p in added.items() if k not in pages)
hidden('test-8101-8201')
assert preview(**template)['count']==0
assert preview(kind='import',csv=api(kind='export')['csv'])['count']==0
undo(item,4)
assert edit()[1]==pages
csv=base.splitlines()[0]+'\n'+f'8002;{lid};csv-test;ocf_brand=99999;=test;X;Y;"Text; 1";;0\nbad\n8002;{lid};csv-test2;ocf_brand=8102;Manual;Test;Z;;;1\n'
item=commit(2,kind='import',csv=csv)
assert preview(kind='import',csv=csv)['count']==0
assert "'=test" in api(kind='export')['csv']
new=next(k for k,p in edit()[1].items() if p['slug']=='csv-test')
assert 'batch_missing' in str(api(kind='inspect',page=new))
undo(item,2)
assert api(kind='export')['csv']==base
links=dict(kind='assign',csv='product_id;filter_id\n10001;812\n10001;811\n10001;811\n999999;811\n10002;812')
assert [r[0] for r in preview(**links)['rows']]==['batch_skip','batch_add','batch_skip','batch_invalid','batch_add']
item=commit(2,**links)
assert preview(**links)['count']==0
undo(item,2)
assert preview(**links)['count']==2
assert edit()[1]==pages
print(port,'PASS generation, CSV, invalid row, no duplicates, native assignments, undo')
# The editor only renders one page of rows. Check the boundary and combined filters.
large=dict(template,limit=50,axes='ocf_brand='+','.join(f'{n}:Brand {n}' for n in range(9001,9051)))
item=commit(50,**large)
started=time.perf_counter()
seen=set()
for number,count in [(1,20),(2,20),(3,10)]:
    body=go(route+'.collections&user_token='+user+'&state=draft&tile=no&category=8002&q=Brand&locale='+str(lid)+'&page='+str(number))
    slugs=re.findall('data-slug="([^"]+)"',body)
    assert len(slugs)==count and not seen.intersection(slugs) and 'data-found>50<' in body
    seen.update(slugs)
assert len(seen)==50
print(port,'PASS list 20+20+10 ms',round(1000*(time.perf_counter()-started)))
undo(item,50)
assert api(kind='export')['csv']==base
# Destructive fixture phase, only after the snapshot, browser and listing checks.
if '--manual' in sys.argv:
    import landing_admin as admin
    single=dict(template,axes='ocf_brand=8103:C',slug='manual-{id}')
    item=commit(1,**single)
    admin.rev,current=edit()
    key=next(k for k,p in current.items() if p['slug']=='manual-8103')
    values=dict(admin.record,slug='manual-8103',source='ocf_brand=8103',title='Revised by editor')
    assert admin.send('save',key,**values).get('id')==key
    assert 'error' in api(kind='undo',undo=item['id'])
    assert preview(**single)['count']==0
    admin.rev,current=edit()
    assert admin.send('publish',key).get('success')
    assert 'error' in api(kind='undo',undo=item['id'])
    assert 'Revised by editor' in api(kind='export')['csv']
    assert edit()[1][key]['live']
    print(port,'PASS manual edits and live page protected')
