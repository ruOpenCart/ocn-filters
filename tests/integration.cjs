// Run after integration.sql and languages.sql. Only localhost is used.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
async function test(browser, port, lang) {
  const page = await browser.newPage({ viewport: { width: 1440, height: 950 } })
  try {
    page.setDefaultTimeout(18000)
    const errors = []
    page.on('pageerror', e => errors.push(e.message))
    await page.route('**/*', r => new URL(r.request().url()).hostname === 'localhost' ? r.continue() : r.abort())
    const base = 'http://localhost:' + port + '/index.php?language=' + lang + '&route='
    const other = lang === 'en-gb' ? 'ru-ru' : 'en-gb'
    const total = n => page.waitForFunction(n => document.querySelector('b[data-total]')?.textContent === String(n), n)
    const ids = () => page.locator('#content input[name=product_id]').evaluateAll(nodes => nodes.map(n => +n.value))
    const apply = async (key,value,n) => {
      await page.locator('input[name="ocf_'+key+'[]"][value="'+value+'"]').check()
      await total(n)
      await page.locator('.ocf-apply').click()
      await page.waitForURL(u => u.searchParams.get('ocf_'+key) === String(value))
      await page.waitForSelector('.ocf-chips')
    }
    const change = async params => {
      const choice = page.locator('#form-language [data-code="'+other+'"]').first()
      await choice.evaluate(el => el.click())
      await page.waitForURL(u => u.searchParams.get('language')===other)
      for (const [key,value] of Object.entries(params)) assert.equal(new URL(page.url()).searchParams.get(key),value)
      await page.waitForSelector('.ocf-chips')
    }
    await page.goto(base+'product/search&search=NEEDLE&category_id=8003&sort=p.model&order=DESC&limit=10')
    await total(40)
    await apply('brand',8101,13)
    await total(13)
    await page.locator('.pagination a').filter({hasText:/^2$/}).first().click()
    await page.waitForURL(/page=2/)
    await page.waitForFunction(() => document.querySelector('#content input[name=product_id]')?.value==='10009')
    await change({search:'NEEDLE',category_id:'8003',ocf_brand:'8101',page:'2'})
    await total(13)
    assert.deepEqual(await ids(),[10009,10006,10003])
    await page.locator('.ocf-reset:visible').first().click()
    await total(40)
    assert.equal(new URL(page.url()).searchParams.get('search'),'NEEDLE')
    assert.equal(new URL(page.url()).searchParams.get('page'),null)
    await page.goto(base+'extension/ocn_promotions/module/promotions.info&module_id=8014')
    await total(5)
    await apply('o804',8201,2)
    await change({module_id:'8014',ocf_o804:'8201'})
    assert.deepEqual(await ids(),[10024,10012])
    await page.locator('.ocf-reset:visible').first().click()
    await total(5)
    assert.deepEqual(await ids(),[10024,10006,10018,10012,10042])
    assert.deepEqual(errors,[])
    console.log(port,'PASS language, pagination, SKU, campaign, reset')
  } catch (e) {
    console.error(port,page.url().slice(0,220),await page.locator('#form-language input[name=redirect]').first().getAttribute('value',{timeout:500}).catch(()=>null))
    throw e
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
