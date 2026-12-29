// Local catalog.sql, Playwright and Chromium.
const {chromium} = require('playwright-core')
const assert = require('node:assert/strict')
async function test(browser, port, lang) {
  const page = await browser.newPage({viewport:{width:1728,height:1266}})
  const origin = 'http://localhost:' + Number(port) + '/'
  const errors = []
  page.on('pageerror',e=>errors.push(e.message))
  await page.route('**/*',r=>r.request().url().startsWith(origin)?r.continue():r.abort())
  const base = origin+'index.php?route=product/category&language='+lang+'&path=8001_8002&sort=p.model&order=DESC&limit=10&ocf_brand=8101&ocf_o804=8201'
  const total = n=>page.waitForFunction(n=>document.querySelector('b[data-total]').textContent===String(n),n)
  const guide = page.locator('[data-guide]')
  const stock = page.locator('[name=ocf_stock]')
  const group=key=>page.locator('[data-group="'+key+'"]')
  const title=key=>group(key).locator('.ocf-section')
  const selected=key=>group(key).locator('.ocf-selection')
  const brand=group('brand').locator('input[value="8101"]')
  try{
    page.setDefaultTimeout(12000)
    await page.goto(base)
    const cookies=page.locator('#cookie button').first()
    if(await cookies.isVisible()) await cookies.click()
    await total(125)
    const lookup=page.locator('.ocf-lookup')
    const undo=page.locator('.ocf-undo')
    const state=()=>page.locator('.ocf-form').evaluate(form=>[
      ...Array.from(form.querySelectorAll('input[name^=ocf_],input[data-bound]'),el=>[el.value,el.checked,el.disabled]),
      ...Array.from(form.querySelectorAll('.ocf-option small,.ocf-selection,[data-total]'),el=>el.textContent),
      form.querySelector('.ocf-bars')?.innerHTML
    ])
    let requests=0
    page.on('request',r=>{if(r.url().includes('filters.preview'))requests++})
    assert.ok(await undo.isHidden())
    const initial=await state()
    await stock.check()
    await total(100)
    await undo.click()
    assert.deepEqual(await state(),initial)
    assert.equal(requests,1)
    assert.equal(page.url(),base)
    assert.ok(await undo.isHidden())
    await lookup.fill('ocf a')
    await group('brand').locator('.ocf-clear-group').click()
    await total(375)
    await undo.click()
    assert.equal(await lookup.inputValue(),'ocf a')
    assert.deepEqual(await state(),initial)
    await lookup.fill('')
    await guide.click()
    await page.locator('[name=ocf_min]').fill('60000')
    await undo.click()
    assert.equal(await page.locator('.ocf-guided').count(),1)
    assert.deepEqual(await state(),initial)
    await guide.click()
    await page.route('**/*filters.preview*', async route=>{
      const response=await route.fetch()
      await new Promise(resolve=>setTimeout(resolve,550))
      await route.fulfill({response}).catch(()=>{})
    })
    const started=page.waitForRequest(r=>r.url().includes('filters.preview'))
    await stock.check()
    await started
    await undo.click()
    await page.waitForTimeout(950)
    assert.deepEqual(await state(),initial)
    assert.equal(requests,3)
    await page.setViewportSize({width:320,height:700})
    await page.locator('.ocf-open').click()
    await stock.check()
    await undo.click()
    assert.deepEqual(await state(),initial)
    assert.ok(await page.locator('dialog .ocf-form').isVisible())
    await page.keyboard.press('Escape')
    await page.locator('.ocf-open').click()
    await stock.check()
    await stock.uncheck()
    assert.ok(await undo.isHidden())
    await page.goto(origin+'index.php?route=product/category&language='+lang+'&path=8004&limit=25')
    await page.locator('.ocf-open').click()
    const before=await state()
    await page.locator('[name=ocf_a806_from]').fill('1.5')
    await page.locator('input[value="8301"]').check()
    await undo.click()
    assert.deepEqual(await state(),before)
    assert.deepEqual(errors,[])
    console.log(port,'PASS undo preview, lookup, wizard, delayed response, mobile reopen')
  }finally{await page.close()}
}
;(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH})
 try { for(const a of process.argv.slice(2)) {
   try{await test(browser,...a.split(','))}catch(e){console.error(a,e.message.slice(0,300),e.stack.match(/undo.cjs:\d+/)?.[0]);process.exitCode=1}
 } }
 finally {await browser.close()}
})()
