// Playwright + catalog.sql. Hold each response until the loading state is visible.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
async function test(browser, port, lang, theme) {
  const page = await browser.newPage({viewport:{width:1440,height:900}})
  page.setDefaultTimeout(15000)
  const errors = []
  page.on('pageerror', e => errors.push(e.message))
  await page.route('**/*', route => new URL(route.request().url()).hostname === 'localhost' ? route.continue() : route.abort())
  const base = 'http://localhost:' + port + '/index.php?route=product/category&language='+lang+'&path=8001_8002&sort=p.model&order=DESC&limit=10&ocf_brand=8101&ocf_stock=1'
  const hold = async pattern => {
    let release
    const gate = new Promise(resolve => { release = resolve })
    await page.route(pattern, async route => {
      const abort = await gate
      await (abort ? route.abort() : route.continue()).catch(()=>{})
    },{times:1})
    return release
  }
  const red = page.locator('input[value="8201"]')
  const count = page.locator('.ocf-counting')
  const notice = page.locator('.ocf-loading')
  const total = n => page.waitForFunction(n => document.querySelector('b[data-total]')?.textContent === String(n), n)
  try {
    for (const width of [1440,390]) {
      await page.setViewportSize({width,height:900})
      await page.goto(base)
      await total(400)
      if (width===390) await page.locator('.ocf-open').click()
      const release = await hold(/filters\.preview/)
      await red.check()
      await count.waitFor({state:'visible'})
      assert.equal(await count.textContent(),lang==='ru-ru'?'Считаем…':'Counting…')
      assert.equal(await count.evaluate(el=>getComputedStyle(el,'::before').animationName),'ocf-spin')
      assert.equal(await notice.count(),0)
      await page.waitForTimeout(450)
      release()
      await total(100)
      assert.ok(!await count.isVisible())
      const finish = await hold(/ocf_o804=8201/)
      await page.locator('.ocf-apply').click()
      await notice.waitFor({state:'visible'})
      assert.equal(await notice.textContent(),lang==='ru-ru'?'Загружаем товары…':'Loading products…')
      const box = await notice.boundingBox()
      assert.ok(box.x>=0 && box.x+box.width<=width && box.y>=0 && box.y+box.height<=900,JSON.stringify(box))
      finish()
      await page.waitForURL(/ocf_o804=8201/)
      await notice.waitFor({state:'detached'})
      await total(100)
      assert.equal(await page.locator('#product-list input[name=product_id]').first().inputValue(),'11488')
      console.log(port,width,'PASS preview and apply')
    }
    await page.setViewportSize({width:1440,height:900})
    await page.goto(base)
    const fail = await hold(/filters\.preview/)
    await red.check()
    await count.waitFor()
    fail(true)
    await total('—')
    assert.ok(!await count.isVisible())
    const done = await hold(/ocf_o804=8201/)
    await page.locator('.ocf-apply').click()
    await notice.waitFor()
    if (theme) done(true)
    else {
      await red.uncheck()
      done()
      await total(400)
    }
    await notice.waitFor({state:'detached'})
    assert.deepEqual(errors,[])
    console.log(port,'PASS failed preview and cancelled or failed listing')
  } finally { await page.close() }
}
;(async () => {
  const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH })
  try {
    for (const arg of process.argv.slice(2)) {
      try { await test(browser, ...arg.split(',')) } catch (e) { console.error(arg, e.stack.slice(0,600)); process.exitCode = 1 }
    }
  } finally { await browser.close() }
})()
