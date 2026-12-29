"""Disposable standard profile only. Enable a chain, measure the same category, restore it."""
import html, json, re, subprocess, sys
from pathlib import Path
from landing_admin import port, lang, go, route, user, base, op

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


rev,old=read()
assert 'c8002' not in old
for invalid in ['o804','name','brand;stock']:
    assert 'error' in save(dict(old,c8002={'o804.requires':invalid}),rev)
target=dict(old,c8002={'o804.requires':'brand','f801.requires':'o804'})
assert 'success' in save(target,rev)
try:
    assert read()[1]==target
    url=base.split('extension/')[0]+'product/category&language='+lang+'&path=8001_8002'
    body=op.open(url).read().decode()
    assert 'data-requires="brand"' in body and 'data-requires="o804"' in body
    for script in ['storefront.py','timing.py']:
        subprocess.run([sys.executable,'-B','-X','utf8',str(Path(__file__).with_name(script)),str(port),lang,'--dependencies'],check=True)
finally:
    assert 'success' in save(old,read()[0])
    assert read()[1]==old
