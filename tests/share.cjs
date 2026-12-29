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
    // Exercise both browser outcomes without touching the operator's clipboard.
    await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', {value:{
      writeText: async text => {
        if (window.blockCopy) throw Error('Test denial')
        window.copied = text
      }
    }}))
    const share = page.locator('.ocf-share')
    const field = page.locator('.ocf-share-url')
    const copy = async () => {
      await page.evaluate(() => { window.copied = '' })
      await share.press('Enter')
      await page.waitForFunction(() => !!window.copied)
      const link = new URL(await page.evaluate(() => window.copied))
      assert.equal(link.origin, new URL(base).origin)
      for (const key of ['user_token','tracking','source','page','ocf_bad']) assert.ok(!link.searchParams.has(key), key)
      assert.equal(link.hash,'')
      assert.equal(await page.locator('.ocf-share-status').textContent(),lang==='ru-ru'?'Ссылка скопирована':'Link copied')
      return link
    }
    const category = base+'product/category&path=8001_8002&sort=p.model&order=DESC&limit=10'
    await page.goto(category+'&ocf_brand=8101&ocf_o804=8201&page=2&user_token=test&tracking=test&ocf_bad=test#example')
    const cookies=page.locator('#cookie button').first()
    if(await cookies.isVisible()) await cookies.click()
    await total(125)
    await page.locator('[name=ocf_stock]').check()
    await total(100)
    const first = await copy()
    assert.equal(first.searchParams.get('ocf_brand'),'8101')
    assert.equal(first.searchParams.get('ocf_o804'),'8201')
    assert.ok(!first.searchParams.has('ocf_stock'))
    await page.locator('.ocf-apply').click()
    await page.waitForURL(u=>u.searchParams.get('ocf_stock')==='1')
    await total(100)
    const applied = await copy()
    assert.equal(applied.searchParams.get('ocf_stock'),'1')
    const recipient = await browser.newPage()
    try {
      await recipient.route('**/*',r=>new URL(r.request().url()).origin===first.origin?r.continue():r.abort())
      await recipient.goto(applied.href)
      assert.deepEqual(await recipient.locator('#content input[name=product_id]').evaluateAll(nodes=>nodes.map(n=>+n.value)),await ids())
      assert.equal(await recipient.locator('b[data-total]').textContent(),'100')
    } finally { await recipient.close() }
    await page.setViewportSize({width:320,height:810})
    await page.evaluate(()=>{window.blockCopy=true})
    await share.click()
    await field.waitFor()
    assert.equal(await field.inputValue(),applied.href)
    assert.ok(await field.evaluate(el=>el.readOnly && el.selectionStart===0 && el.selectionEnd===el.value.length && el.getBoundingClientRect().right<=innerWidth))
    await page.goto(base+'product/search&search=NEEDLE&category_id=8003&ocf_brand=8101')
    await total(13)
    const search=await copy()
    assert.equal(search.searchParams.get('search'),'NEEDLE')
    assert.equal(search.searchParams.get('category_id'),'8003')
    await page.goto(base+'extension/ocn_promotions/module/promotions.info&module_id=8014&ocf_o804=8201')
    await total(2)
    assert.equal((await copy()).searchParams.get('module_id'),'8014')
    await page.goto(base+'extension/ocn_filters/module/landing&oc_pick=red-shirts&page=2')
    const landing = await copy()
    assert.equal(landing.searchParams.get('oc_pick'),'red-shirts')
    assert.ok(!landing.searchParams.has('ocf_stock'))
    await page.goto(category)
    assert.equal(await share.count(),0)
    assert.deepEqual(errors,[])
    console.log(port,'PASS applied link, clipboard fallback, fresh session, search, campaign, landing')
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
