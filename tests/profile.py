"""Apply test rules only to a disposable extended.sql database through the admin API."""
import http.cookiejar as cookies, urllib.request as req, urllib.parse as url, html, json, re
import os, sys
if os.environ.get("OCF_DISPOSABLE") != "1":
    raise SystemExit("Only for a disposable extended.sql store")
b='http://localhost:'+str(int(sys.argv[1]))+'/admin/index.php?route='
op=req.build_opener(req.ProxyHandler({}),req.HTTPCookieProcessor(cookies.CookieJar()))
def go(path,data=None):
    try:
        return op.open(b+path,url.urlencode(data).encode() if data else None,timeout=90).read().decode()
    except Exception as e:
        raise RuntimeError(type(e).__name__) from None
token=re.search('login_token=([a-zA-Z0-9]+)',go('common/login'))[1]
login=json.loads(go('common/login.login&login_token='+token,dict(username=os.environ['OCF_USER'],password=os.environ['OCF_PASS'])))
user=re.search('user_token=([a-zA-Z0-9]+)',login['redirect'])[1]

route='extension/ocn_filters/module/filters'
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
rules13={k:'1' for k in 'category warehouse fresh rating reviews tag weight length width height'.split()}
rules13.update({'a806.separator':',','a806.numeric':'1','a806.unit':'л','a806.mode':'range','a807.separator':',','a807.aliases':'х/б=хлопок','a808.pins':'64|42','a808.mode':'search','fresh.days':'5','brand.mode':'logo','o804.mode':'color','o806.mode':'single'})
rev,profiles=read()
assert profiles['c8001']['o804.order']=='1' and profiles['c8003']['f801.visible']=='0'
target=dict(profiles,c8004=rules13)
assert 'error' in save(dict(profiles,c8004={'a807.aliases':'a=b\na=c'}),rev)
assert 'error' in save(dict(profiles,c8004={'fresh.days':'-1'}),rev)
if target!=profiles:
    first=save(target,rev)
    assert 'review' in first,str(first)[:180]
    assert '500 мл' in str(first['examples']) and '1.5 л' in str(first['examples']),str(first['examples'])[:160]
    assert read()[1]==profiles
    result=save(target,rev,first['review'])
    assert 'success' in result,str(result)[:150]
    assert read()[1]==target
sample=json.loads(go(route+'.preview&user_token='+user+'&category_id=8004&store_id=0'))
assert sample['total']==12 and 'weight' in sample['groups'],sample
print('PASS',b[:21],'admin')
