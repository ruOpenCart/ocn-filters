// Disposable localhost shop only. Requires landing_admin.py.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
if (process.env.OCF_DISPOSABLE !== '1') process.exit(2)
async function test(browser,port,lang) {
  const page=await browser.newPage({viewport:{width:1728,height:1266}})
  try {
    page.setDefaultTimeout(45000)
    const errors=[]
    page.on('pageerror',e=>errors.push(e.message))
    const origin='http://localhost:'+Number(port)+'/'
    await page.route('**/*',r=>r.request().url().startsWith(origin)?r.continue():r.abort())
    const admin=origin+'admin/index.php?route='
    const request=page.request
    const token=(await (await request.get(admin+'common/login')).text()).match(/login_token=(\w+)/)[1]
    const {redirect}=await (await request.post(admin+'common/login.login&login_token='+token,{form:{
      username:process.env.OCF_USER,password:process.env.OCF_PASS
    }})).json()
    const path=admin+'extension/ocn_filters/module/filters&user_token='+redirect.match(/user_token=(\w+)/)[1]
    await page.goto(path)
    const $=selector=>page.locator(selector)
    const form=$('#form-module')
    const initial=await $('[name=profiles]').inputValue()
    page.on('dialog',d=>d.accept())
    async function save(){
      await form.evaluate(f=>f.requestSubmit())
      await page.waitForFunction(()=>!document.querySelector('#form-module').hasAttribute('aria-busy'))
      assert.ok(await $('[data-message].alert-success').isVisible(),(await $('[data-message]').innerText()).slice(0,150))
    }
    const base=origin+'index.php?route=product/category&language='+lang+'&path=8001_8002&sort=p.model&order=DESC&limit=10'
    const scope=$('[data-scope]')
    async function set(category,key,parent){
      await scope.selectOption(category)
      await $('[data-group]').selectOption(key)
      await $('[data-prop=requires]').selectOption(parent)
    }
    await $('#filters-tab-profiles').click()
    await set('c8002','f801','o804')
    await save()
    try{
      const total=n=>page.waitForFunction(n=>document.querySelector('b[data-total]')?.textContent===String(n),n)
      const ids=async residue=>{
        const actual=await $('#product-list input[name=product_id]').evaluateAll(list=>list.map(el=>+el.value))
        const expected=Array.from({length:1500},(_,i)=>1500-i).filter(i=>i%4===residue).slice(0,10).map(i=>10000+i)
        assert.deepEqual(actual,expected)
      }
      const input=(key,value)=>$('[name="ocf_'+key+'[]"][value="'+value+'"]')
      const red=input('o804',8201), blue=input('o804',8202), compatible=input('o804',8203)
      const child=input('f801',811)
      const start=base+'&ocf_o804=8201&ocf_f801=811'
      await page.route('**/*filters.preview*',async r=>{
        if(!r.request().url().startsWith(origin)) return r.abort()
        const response=await r.fetch()
        await new Promise(resolve=>setTimeout(resolve,350))
        await r.fulfill({response}).catch(()=>{})
      })
      for (const width of [390,1440]) {
        await page.setViewportSize({width,height:880})
        for(const mode of ['immediate','pending','compatible','redo',...(width===1440?['auto']:[])]) {
          await page.goto(start)
          const cookies=$('#cookie button').first()
          if(await cookies.isVisible()) await cookies.click()
          await total(375)
          await ids(0)
          await page.evaluate(()=>window.sameDocument=true)
          if(width<500) await $('.ocf-open').click()
          if(mode==='auto') await $('[data-auto-apply]').click()
          const keep=mode==='compatible'
          const next=keep?compatible:blue
          const request=mode==='pending'?page.waitForRequest(r=>r.url().includes('filters.preview')):null
          await red.uncheck()
          if(request) await request
          await next.check()
          if(mode==='redo') {
            await $('.ocf-undo').click()
            assert.ok(await red.isChecked() && await child.isChecked())
            await $('.ocf-redo').click()
          }
          if(mode==='pending') {
            await total(375)
            assert.ok(!await child.isChecked())
          }
          if(mode!=='auto') await $('.ocf-apply').click()
          await page.waitForURL(url=>url.searchParams.get('ocf_o804')===(keep?'8203':'8202'))
          await total(375)
          assert.equal(new URL(page.url()).searchParams.get('ocf_f801'),keep?'811':null)
          assert.equal(await child.isChecked(),keep)
          await ids(keep?2:1)
          await page.goBack()
          await page.waitForFunction(()=>document.querySelector('[name="ocf_o804[]"][value="8201"]')?.checked)
          await total(375)
          await ids(0)
          assert.ok(await red.isChecked() && await child.isChecked())
          assert.ok(await page.evaluate(()=>window.sameDocument))
          if(width<500) await $('.ocf-open').click()
          await $('.ocf-foot .ocf-reset').click()
          await total(1500)
          assert.ok(!page.url().includes('ocf_o804')&&!page.url().includes('ocf_f801'))
          console.log(port,lang,width,mode,'PASS totals, IDs, URL, Back, reset')
        }
      }
      assert.deepEqual(errors,[])
    }finally{
      await page.goto(path)
      await $('[name=profiles]').evaluate((el,data)=>{el.value=data},initial)
      await save()
    }
  } finally {await page.close()}
}
;(async()=>{
  const browser=await chromium.launch({executablePath:process.env.CHROME_PATH})
  try {
    for (const arg of process.argv.slice(2)) {
      try {await test(browser,...arg.split(','))} catch(e){console.error(arg,e.stack.replace(/(token=)\w+/g,'$1...').slice(0,480));process.exitCode=1}
    }
  } finally {await browser.close()}
})()
