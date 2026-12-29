// Run against catalog.sql with playwright-core and Chromium.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
async function test(browser, port, lang, theme) {
  const page = await browser.newPage({ viewport: { width: 1440, height: 950 } })
  try {
    page.setDefaultTimeout(12000)
    const errors = []
    page.on('pageerror', error => errors.push(error.message))
    await page.route('**/*', route => new URL(route.request().url()).hostname === 'localhost' ? route.continue() : route.abort())
    const base = 'http://localhost:' + port + '/index.php?route=product/category&language=' + lang + '&path=8001_8002&sort=p.model&order=DESC&limit=10'
    const total = n => page.waitForFunction(n => document.querySelector('b[data-total]')?.textContent === String(n), n)
    const ids = () => page.locator('#product-list input[name=product_id]').evaluateAll(nodes => nodes.map(n => +n.value))
    const ready = n => page.waitForFunction(n => +document.querySelector('#product-list input[name=product_id]')?.value === n, n)
    await page.goto(base + '&ocf_brand=8101&ocf_stock=1')
    await total(400)
    await page.evaluate(() => { window.testDocument = true })
    const red = page.locator('input[value="8201"]')
    const stale = '**/*preview*'
    let release
    const delayed = new Promise(resolve => { release = resolve })
    const first = page.waitForRequest(/filters.preview/)
    await page.route(stale, async route => {
      await delayed
      await route.fulfill({ json: { total: 999, counts: {} } }).catch(() => {})
    }, { times: 1 })
    await red.check()
    await first
    await red.uncheck()
    await total(400)
    release()
    await page.waitForTimeout(250)
    assert.equal(await page.locator('b[data-total]').textContent(), '400')
    await red.check()
    await total(100)
    await page.locator('.ocf-apply').click()
    await page.waitForURL(/ocf_o804=8201/)
    await ready(11488)
    assert.equal((await ids()).length, 10)
    assert.ok(await page.evaluate(() => window.testDocument), 'full navigation on apply')
    console.log(port, 'applied', await page.evaluate(() => document.activeElement.className))
    await page.goBack()
    await ready(11497)
    await total(400)
    assert.ok(await page.evaluate(() => window.testDocument))
    await page.goForward()
    await ready(11488)
    await total(100)
    if (!theme) {
      await page.locator('.pagination a').filter({hasText:/^2$/}).first().click()
      await page.waitForURL(/page=2/)
      await ready(11344)
      const sort = page.locator('#input-sort')
      const asc = await sort.locator('option').evaluateAll(os => os.find(o => /sort=p.model.*order=ASC/.test(o.value)).value)
      await sort.selectOption(asc)
      await page.waitForURL(/order=ASC/)
      await page.waitForFunction(() => document.activeElement.id === 'input-sort')
      assert.ok((await ids()).every((v,i,a) => !i || a[i-1]<v))
      await page.locator('#input-limit').selectOption({label:'25'})
      await page.waitForURL(/limit=25/)
      await page.waitForFunction(() => document.querySelectorAll('#product-list input[name=product_id]').length === 25)
      assert.ok(await page.evaluate(() => window.testDocument))
      await page.locator('.ocf-foot .ocf-reset').click()
      await total(1500)
      await page.locator('input[name=ocf_min]').fill('9999')
      await page.locator('.ocf-apply').click()
      await page.waitForURL(/ocf_min=9999/)
      await total(0)
      assert.deepEqual(await ids(), [])
      await page.locator('.ocf-foot .ocf-reset').click()
      await total(1500)
      assert.ok(await page.evaluate(() => window.testDocument))
      await page.route('**/*preview*', route => route.abort())
      await red.check()
      await page.waitForFunction(() => document.querySelector('b[data-total]').textContent === '—')
      await page.route('**/*ocf_o804*', route => route.request().resourceType() === 'fetch' ? route.abort() : route.continue())
      await page.locator('.ocf-apply').click()
      await page.waitForURL(/ocf_o804=8201/)
      await total(375)
      assert.ok(!await page.evaluate(() => window.testDocument))
      await page.unroute('**/*preview*')
      await page.unroute('**/*ocf_o804*')
    }
    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto(base + '&ocf_brand=8101&ocf_stock=1')
    await page.locator('.ocf-open').click()
    await red.check()
    await total(100)
    await page.locator('.ocf-apply').click()
    await page.waitForURL(/ocf_o804=8201/)
    await ready(11488)
    assert.equal(await page.locator('dialog[open]').count(), 0)
    if (!theme) {
      await page.waitForFunction(() => document.activeElement.matches('.ocf-open'))
      assert.match(await page.locator('#ocf-status').textContent(), /100/)
    }
    assert.deepEqual(errors, [])
    console.log(port, 'PASS')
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
