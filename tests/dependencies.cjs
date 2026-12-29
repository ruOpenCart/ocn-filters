// Disposable localhost shop only. Requires landing_admin.py.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
if (process.env.OCF_DISPOSABLE !== '1') process.exit(2)
async function test(browser,port,lang) {
  const page=await browser.newPage({viewport:{width:1728,height:1266}})
  try {
    page.setDefaultTimeout(12000)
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
    await set('c8001','o804','brand')
    await set('c8002','brand','o804')
    await form.evaluate(f=>f.requestSubmit())
    await $('[data-message].alert-danger').waitFor()
    await set('c8002','brand','')
    await set('c8002','f801','o804')
    await set('c8003','o804','none')
    await set('c8004','o804','a806')
    await scope.selectOption('c8002')
    await $('[data-group]').selectOption('o804')
    await $('[data-preview]').click()
    await $('[data-examples] .text-primary').first().waitFor()
    if(process.env.OCF_SHOT && lang==='ru-ru') await $('[data-prop=requires]').locator('..').screenshot({path:process.env.OCF_SHOT})
    await save()
    try {
      const brand=$('[name="ocf_brand[]"][value="8101"]')
      const color=$('[name="ocf_o804[]"][value="8201"]')
      const native=$('[name="ocf_f801[]"][value="811"]')
      const total=n=>page.waitForFunction(n=>document.querySelector('b[data-total]').textContent===String(n),n)
      await page.goto(base)
      const cookies=$('#cookie button').first()
      if(await cookies.isVisible()) await cookies.click()
      assert.ok(await color.isHidden() && await native.isHidden())
      await $('.ocf-lookup').fill('Red')
      assert.ok(await color.isHidden())
      await $('.ocf-lookup').fill('')
      await brand.check()
      await total(500)
      assert.ok(await color.isVisible() && await native.isHidden())
      await color.check()
      await total(125)
      assert.ok(await native.isVisible())
      await $('.ocf-undo').click()
      assert.ok(await color.isHidden())
      await $('.ocf-redo').click()
      await total(125)
      await brand.uncheck()
      await total(375)
      assert.ok(await color.isVisible() && await color.isChecked())
      await color.uncheck()
      assert.ok(await color.isHidden() && await native.isHidden())
      await $('[data-guide]').click()
      for(let i=0;i<15 && !await brand.isVisible();i++) await $('[data-next]').click()
      await brand.check()
      await $('[data-next]').click()
      assert.ok(await color.isVisible())
      await color.check()
      await $('[data-guide]').click()
      await native.check()
      await $('[name=ocf_stock]').check()
      await total(100)
      await $('.ocf-apply').click()
      await page.waitForURL(/ocf_brand/)
      await total(100)
      const ids=await $('#product-list input[name=product_id]').evaluateAll(list=>list.map(el=>+el.value))
      assert.deepEqual(ids,Array.from({length:1500},(_,i)=>1500-i).filter(i=>i%12===0 && i%5).slice(0,10).map(i=>10000+i))
      await page.goto(base+'&ocf_o804=8202&ocf_f801=811')
      await total(0)
      assert.ok(await native.isChecked() && await native.isVisible())
      await page.goto(base.replace('8001_8002','8001_8003'))
      assert.ok(await color.isVisible())
      await page.goto(base.replace('8001_8002','8004'))
      assert.ok(await color.isHidden())
      await $('[name=ocf_a806_from]').fill('1')
      assert.ok(await color.isVisible())
      for(const width of [390,320]){
        await page.setViewportSize({width,height:800})
        await page.goto(base)
        assert.ok(await $('[data-jump=o804]').isHidden())
        await $('[data-jump=brand]').click()
        await brand.check()
        assert.ok(await color.isVisible())
        await page.keyboard.press('Escape')
        await $('dialog[open]').waitFor({state:'detached'})
        await $('.ocf > .ocf-form').waitFor({state:'attached'})
        assert.ok(await $('[data-jump=o804]').isHidden())
        await page.goto(base+'&ocf_o804=8201')
        await $('[data-jump=o804]').click()
        assert.ok(await color.isChecked())
        await color.uncheck()
        assert.ok(await color.isHidden())
      }
      assert.deepEqual(errors,[])
      console.log(port,'PASS inheritance, cycle, wizard, undo, redo, range, deep link, empty, IDs, mobile')
    } finally {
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
