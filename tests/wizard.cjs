// Local catalog.sql, Playwright and Chromium.
const {chromium} = require('playwright-core')
const assert = require('node:assert/strict')
async function test(browser, port, lang) {
  const page = await browser.newPage({viewport:{width:1728,height:1266}})
  const origin = 'http://localhost:' + Number(port) + '/'
  const errors = []
  page.on('pageerror',e=>errors.push(e.message))
  await page.route('**/*',r=>r.request().url().startsWith(origin)?r.continue():r.abort())
  const base = origin+'index.php?route=product/category&language='+lang+'&path=8001_8002&sort=p.model&order=DESC&limit=100'
  const total = n=>page.waitForFunction(n=>document.querySelector('b[data-total]').textContent===String(n),n)
  const guide = page.locator('[data-guide]')
  const stock = page.locator('[name=ocf_stock]')
  async function choose(name,value,n) {
    const field = page.locator('input[name="'+name+'[]"][value="'+value+'"]')
    assert.equal(await field.count(),1)
    for(let i=0;i<40 && !await field.isVisible();i++) await page.locator(name==='ocf_brand'?'[data-next]':'[data-prev]').click()
    await field.check()
    await total(n)
  }
  try {
    page.setDefaultTimeout(9000)
    await page.goto(base)
    const cookies=page.locator('#cookie button').first()
    if(await cookies.isVisible()) await cookies.click()
    await guide.focus()
    await page.keyboard.press('Enter')
    assert.equal(await page.locator('.ocf-grid > :visible').count(),1)
    await stock.check()
    await total(1200)
    if(process.env.OCF_SHOT && lang==='ru-ru') await page.screenshot({path:process.env.OCF_SHOT})
    await page.locator('[data-next]').click()
    await page.locator('[data-prev]').click()
    assert.ok(await stock.isChecked())
    await choose('ocf_brand','8101',400)
    await choose('ocf_o804','8201',100)
    await guide.click()
    assert.ok(await stock.isVisible() && await stock.isChecked())
    await page.locator('.ocf-apply').click()
    await page.waitForURL(/ocf_brand/)
    await total(100)
    const ids = await page.locator('#product-list input[name=product_id]').evaluateAll(els=>els.map(el=>+el.value))
    assert.deepEqual(ids,Array.from({length:1500},(_,i)=>1500-i).filter(i=>i%12===0 && i%5).map(i=>10000+i))
    for(const width of [1440,768,390,320]){
      await page.setViewportSize({width,height:930})
      await page.goto(base)
      const open = page.locator('.ocf-open')
      if(await open.isVisible()) await open.click()
      await guide.click()
      await page.locator('[data-next]').click()
      assert.ok(await page.locator('.ocf-wizard').evaluate(el=>el.scrollWidth<=el.clientWidth+1))
      if(await page.locator('.ocf dialog[open]').count()){
        await page.keyboard.press('Escape')
        await open.click()
        assert.equal(await guide.getAttribute('aria-pressed'),'false')
      }
    }
    assert.deepEqual(errors,[])
    console.log(port,'PASS wizard, stock, brand, option, IDs, cancellation')
  }finally{await page.close()}
}
;(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH})
 try { for(const a of process.argv.slice(2)) await test(browser,...a.split(',')) }
 finally {await browser.close()}
})()
