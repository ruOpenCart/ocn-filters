// Local catalog.sql, Playwright and Chromium.
const {chromium} = require('playwright-core')
const assert = require('node:assert/strict')
async function test(browser, port, lang) {
  const page = await browser.newPage({viewport:{width:1728,height:1266}})
  const origin = 'http://localhost:' + Number(port) + '/'
  const errors = []
  page.on('pageerror',e=>errors.push(e.message))
  await page.route('**/*',r=>r.request().url().startsWith(origin)?r.continue():r.abort())
  const base = origin+'index.php?route=product/category&language='+lang+'&path=8001_8002&sort=p.model&order=DESC&limit=100&ocf_brand=8101&ocf_stock=1&ocf_o804=8201'
  const items = Array.from({length:1500},(_,i)=>1500-i).filter(i=>i%12===0 && i%5)
  try {
    await page.goto(base)
    const bars = page.locator('.ocf-bars button')
    const values = () => bars.evaluateAll(nodes=>nodes.map(b=>[+b.dataset.count,+b.dataset.min,+b.dataset.max]))
    await bars.first().waitFor()
    const bins = await values()
    assert.equal(bins.length,10)
    assert.equal(bins.reduce((n,b)=>n+b[0],0),100)
    for(const [count,min,max] of bins) if(count) assert.equal(items.filter(i=>i/2>=min && i/2<=max).length,count)
    const index = bins.findIndex(b=>b[0]>1)
    const [count,min,max] = bins[index]
    await bars.nth(index).focus()
    if(process.env.OCF_SHOT && lang==='ru-ru') await page.screenshot({path:process.env.OCF_SHOT})
    await page.keyboard.press('Enter')
    await page.waitForFunction(n=>document.querySelector('b[data-total]').textContent===String(n),count)
    assert.equal((await values()).reduce((n,b)=>n+b[0],0),count)
    await page.locator('.ocf-apply').click()
    await page.waitForFunction(n=>document.querySelectorAll('#product-list input[name=product_id]').length===n,count)
    assert.deepEqual(await page.locator('#product-list input[name=product_id]').evaluateAll(els=>els.map(el=>+el.value)),items.filter(i=>i/2>=min && i/2<=max).map(i=>10000+i))
    for(const width of [1440,768,390,320]){
      await page.setViewportSize({width,height:930})
      await page.goto(base)
      const open = page.locator('.ocf-open')
      if(await open.isVisible()) await open.click()
      await bars.first().waitFor()
      assert.ok(await page.locator('.ocf-prices').evaluate(el=>el.scrollWidth<=el.clientWidth+1))
      await bars.nth(index).click()
      await page.waitForFunction(n=>document.querySelector('b[data-total]').textContent===String(n),count)
      if(await page.locator('.ocf dialog[open]').count()){
        await page.keyboard.press('Escape')
        await open.click()
        assert.deepEqual(await values(),bins)
      }
    }
    assert.deepEqual(errors,[])
    console.log(port,'PASS prices, keyboard, applied IDs, mobile, reset',count,min,max)
  }finally{await page.close()}
}
;(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH})
 try { for(const a of process.argv.slice(2)) await test(browser,...a.split(',')) }
 finally {await browser.close()}
})()
