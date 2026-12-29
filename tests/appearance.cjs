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
    const slot=id=>$('[data-items-list] [data-key="'+id+'"]')
    const group=$('[data-group="o804"]')
    const edit=async (id,prop,value)=>{
      const el=slot(id).locator('[data-item="'+prop+'"]')
      await el.fill(value)
      await el.press('Tab')
    }
    let changed=false
    try {
      await $('#filters-tab-profiles').click()
      await $('[data-scope]').selectOption('c8002')
      await $('[data-group]').selectOption('f801')
      await $('[data-appearance] summary').click()
      await slot('811').waitFor()
      await $('[data-group]').selectOption('a805')
      await $('[data-items-list] .ocfv-row').first().waitFor()
      await $('[data-appearance] summary').click()
      await $('[data-group]').selectOption('o804')
      await $('[data-group-order] summary').click()
      const order=$('[data-order-list] [data-key="o804"]')
      await order.locator('button').nth(1).click()
      assert.equal(await $('[data-order-list] .ocfv-row').nth(1).getAttribute('data-key'),'o804')
      await $('[data-group-order] summary').click()
      await $('[data-prop=mode]').selectOption('tiles')
      await $('[data-appearance] summary').click()
      await slot('8201').waitFor()
      await slot('8204').locator('[data-item=hidden]').check()
      await edit('8201','en-gb','Ocean')
      await edit('8201','ru-ru','Океан')
      await edit('8201','color','#1374ab')
      await edit('8202','image','catalog/demo/apple_logo.jpg')
      const head=await $('[data-items-list] .ocfv-row').nth(1).getAttribute('data-key')
      await slot(head).locator('button').first().click()
      const expected=await $('[data-items-list] .ocfv-row').evaluateAll(rows=>rows.map(row=>row.dataset.key).filter(id=>id!=='8204'))
      assert.equal(expected[0],head)
      await save()
      changed=true
      await page.reload()
      await $('#filters-tab-profiles').click()
      await $('[data-scope]').selectOption('c8002')
      await $('[data-group]').selectOption('o804')
      await $('[data-appearance] summary').click()
      await slot('8201').waitFor()
      assert.equal(await slot('8201').locator('[data-item=color]').inputValue(),'#1374ab')
      assert.ok(await slot('8204').locator('[data-item=hidden]').isChecked())
      if(process.env.OCF_SCREEN && lang==='ru-ru'){
        await $('[data-appearance]').evaluate(el=>window.scrollTo({top:el.getBoundingClientRect().top+scrollY-220,behavior:'instant'}))
        await page.screenshot({path:process.env.OCF_SCREEN})
      }
      await page.goto(base)
      const cookies=$('#cookie button').first()
      if(await cookies.isVisible()) await cookies.click()
      assert.deepEqual(await group.locator('.ocf-tiles input').evaluateAll(list=>list.map(el=>el.value)),expected)
      assert.ok((await group.innerText()).includes(lang==='ru-ru'?'Океан':'Ocean'))
      assert.ok(await group.locator('[value="8201"] + span i').evaluate(el=>el.style.backgroundColor==='rgb(19, 116, 171)'))
      assert.ok(await group.locator('.ocf-picture').getAttribute('src'))
      await group.locator('[value="8201"]').check()
      await page.waitForFunction(()=>document.querySelector('b[data-total]').textContent==='375')
      await $('.ocf-apply').click()
      await page.waitForURL(/ocf_o804=8201/)
      const ids=await $('#product-list input[name=product_id]').evaluateAll(list=>list.map(el=>+el.value))
      assert.deepEqual(ids,Array.from({length:10},(_,i)=>11500-i*4))
      await page.goto(base+'&ocf_o804=8204')
      assert.ok(await group.locator('[value="8204"]').isChecked())
      assert.equal(await $('b[data-total]').textContent(),'375')
      await page.setViewportSize({width:320,height:844})
      await $('.ocf-open').click()
      assert.ok(await group.locator('[value="8204"]').isVisible())
      assert.ok(await group.evaluate(el=>el.scrollWidth<=el.clientWidth+1))
      assert.deepEqual(errors,[])
      console.log(port,'PASS order, labels, hidden deep link, colours, pictures, tiles, exact IDs, mobile')
    } finally {
      if(changed){
        await page.goto(path)
        await $('[name=profiles]').evaluate((el,data)=>{el.value=data},initial)
        await save()
      }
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
