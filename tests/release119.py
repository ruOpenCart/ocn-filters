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

from landing_admin import op,lang,base,record
import hashlib,html
start=edit()[0]
rules=dict(kind='rules',category=8002,language=lid,axes='ocf_brand=*\nocf_o804=8201,8202',minimum=1,limit=6,slug='Выбор-{id}',h1='Rule {name}',title='{category} · {name} · {count}',meta='Items {count}',body='Brand {ocf_brand}',noindex=1)
check=preview(**rules)
assert check['count']==6 and 'vybor-8101-8201' in str(check),check
assert preview(**dict(rules,minimum=126))['count']==0
assert preview(**dict(rules,title='Same'))['count']==1
assert 'error' in api(**dict(rules,limit=5))
assert 'error' in api(**dict(rules,title='{unknown}'))
empty=preview(**dict(rules,axes='ocf_o804=8202\nocf_f801=811',body=''))
assert empty['count']==0 and 'batch_empty' in str(empty),empty
item=commit(6,**rules)
try:
    csv=api(kind='export')['csv']
    assert 'noindex' in csv and 'Items 125' in csv,csv[:500]
    assert preview(**rules)['count']==0
    assert preview(kind='import',csv=csv)['count']==0
finally:
    undo(item,6)
assert edit()[0]==start
key=next(k for k,v in pages.items() if v['slug']=='red-shirts')
def publish(flag):
    for action in ['save','publish']:
        data=dict(record,slug='red-shirts',noindex=flag,operation=action,revision=edit()[0],id=key)
        result=json.loads(go(route+'.collection&user_token='+user,data))
        assert result.get('success'),result
def sitemap():
    return op.open(base.replace('landing&','landing.sitemap&')).read()
assert b'red-shirts' in sitemap()
try:
    publish(1)
    assert 'noindex' in op.open(base+'red-shirts').headers.get('X-Robots-Tag','')
    assert b'red-shirts' not in sitemap()
finally:
    publish(0)
assert b'red-shirts' in sitemap() and edit()[0]==start
print(port,'PASS drafts, limits, duplicate, CSV, undo, robots and sitemap')

def read():
    page=go(route+'&user_token='+user)
    assert 'data-parser' in page and 'value="a806"' in page and 'data-prop="days"' in page, 'editor missing'
    page=page.split('id="form-module"',1)[1]
    def val(key):
        return html.unescape(re.search('name="'+key+'" value="([^"]*)"',page)[1])
    return val('revision'),json.loads(val('profiles'))
def save(profiles,rev,review=''):
    settings={'module_filters_'+k:'1' for k in 'status price stock brand options attributes native offers counts'.split()}
    settings.update({'module_filters_'+k:'0' for k in 'category warehouse fresh rating reviews tag weight length width height'.split()})
    return json.loads(go(route+'.save&user_token='+user,dict(settings,revision=rev,profiles=json.dumps(profiles),review=review)))

def apply(target):
    rev=read()[0]
    response=save(target,rev)
    assert 'review' in response,str(response)[:180]
    assert 'success' in save(target,rev,response['review'])
    assert read()[1]==target
def category(path,query):
    return op.open(base.split('extension/')[0]+'product/category&language='+lang+'&path='+path+'&sort=p.model&order=ASC&limit=25&'+query).read().decode()
old=read()[1]
try:
    apply(dict(old,c8004={**old['c8004'],'a806.convert':'1'}))
    for value,extra,wanted in [('0.5','',[20003]),('1.5','&ocf_a807='+hashlib.sha256('хлопок'.encode()).hexdigest()[:16],[20001,20002])]:
        body=category('8004',f'ocf_a806_from={value}&ocf_a806_to={value}'+extra)
        ids=list(map(int,re.findall(r'name="product_id"\s+value="(\d+)"',body)))
        assert ids==wanted,ids
finally:
    if read()[1]!=old: apply(old)
assert not api(kind='stats')['enabled']
try:
    before=api(kind='stats_toggle',enabled=1)['report']
    query='ocf_brand=8101&ocf_o804=8201&ocf_stock=1'
    for _ in range(2):
        assert '<b data-total>100</b>' in category('8001_8002',query)
    category('8001_8002',query+'&page=2')
    assert '<b data-total>0</b>' in category('8001_8002','ocf_o804=8202&ocf_f801=811')
    after=api(kind='stats')['report']
    for group,word,n in [('popular','brand',2),('pairs','8101',2),('empty','811',1)]:
        def hits(report):
            return sum(v for k,v in (report[group] or {}).items() if word in k)
        assert hits(after)-hits(before)==n,(before,after)
finally:
    assert not api(kind='stats_toggle',enabled=0)['enabled']
print(port,'PASS units, aliases, analytics')
