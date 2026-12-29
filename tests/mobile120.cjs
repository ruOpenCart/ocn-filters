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
    const profiles=async()=>JSON.parse(await $('[name=profiles]').inputValue())
    await $('#filters-tab-profiles').click()
    await $('[data-scope]').selectOption('c8004')
    await $('[data-group]').selectOption('a806')
    await $('[data-preview]').click()
    await $('[data-examples] strong').first().waitFor()
    assert.match(await $('[data-result]').innerText(),/12/)
    await $('details:has([data-bulk]) > summary').last().click()
    await $('[data-bulk-mode]').selectOption('flag')
    await $('[data-bulk-field]').selectOption('brand')
    await $('[data-bulk-value]').selectOption('0')
    const targets=['c8002','c8003']
    await $('[data-targets]').selectOption(targets)
    await $('[data-bulk]').click()
    for(const id of targets) assert.deepEqual((await profiles())[id],{...JSON.parse(initial)[id],brand:'0'})
    await $('[data-bulk-undo]').click()
    assert.deepEqual(await profiles(),JSON.parse(initial))
    await $('[data-bulk-mode]').selectOption('group')
    await $('[data-targets]').selectOption(targets)
    if(lang==='ru-ru' && process.env.OCF_SHOT) await $('details:has([data-bulk])').last().screenshot({path:process.env.OCF_SHOT+'.bulk.png'})
    await $('[data-bulk]').click()
    for(const id of targets) assert.equal((await profiles())[id]['a806.unit'],'л')
    await $('[data-bulk-undo]').click()
    assert.deepEqual(await profiles(),JSON.parse(initial))
    await $('[data-bulk-mode]').selectOption('flag')
    await $('[data-targets]').selectOption(targets)
    await $('[data-bulk]').click()
    await save()
    try {
      await page.reload()
      for(const id of targets) assert.equal((await profiles())[id].brand,'0')
      await page.goto(base)
      assert.equal(await $('[data-group="brand"]').count(),0)
    } finally {
      await page.goto(path)
      await $('[name=profiles]').evaluate((el,data)=>{el.value=data},initial)
      await save()
    }
    await page.goto(base)
    assert.ok(await $('[data-group="brand"]').count()>0)
    const jump=$('[data-jump=o804]').first()
    assert.ok(await jump.isHidden())
    for(const width of [390,320]){
      await page.setViewportSize({width,height:740})
      await jump.click()
      const section=$('dialog [data-group=o804] .ocf-section')
      await section.waitFor()
      assert.equal(await section.getAttribute('aria-expanded'),'true')
      assert.ok(await section.evaluate(el=>document.activeElement===el))
      const compact=$('dialog .ocf-compact')
      if(width===390) await compact.click()
      assert.equal(await compact.getAttribute('aria-pressed'),'true')
      if(lang==='ru-ru' && process.env.OCF_SHOT && width===390) await $('dialog[open]').screenshot({path:process.env.OCF_SHOT})
      await $('dialog .ocf-grid').evaluate(el=>el.scrollTop=el.scrollHeight)
      assert.ok(await $('dialog .ocf-apply').evaluate(el=>el.getBoundingClientRect().bottom<=innerHeight))
      if(width===390){
        await page.keyboard.press('Escape')
        await page.waitForFunction(()=>document.activeElement.dataset.jump==='o804')
      }
    }
    await $('dialog input[name="ocf_o804[]"][value="8201"]').check()
    await $('dialog .ocf-apply').click()
    await page.waitForURL(/ocf_o804=8201/)
    const ids=await $('#product-list input[name=product_id]').evaluateAll(list=>list.map(el=>+el.value))
    assert.deepEqual(ids,Array.from({length:10},(_,i)=>11500-i*4))
    assert.deepEqual(errors,[])
    console.log(port,'PASS preview, partial copy, undo, quick buttons, compact, sticky, IDs')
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
