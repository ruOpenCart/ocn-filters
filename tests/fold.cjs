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
  const toggle=page.locator('.ocf-fold:visible,.ocn-facet-toggle:visible')
  const grid=page.locator('.ocf-grid')
  const side=process.env.OCF_SIDE
  try {
    page.setDefaultTimeout(10000)
    await page.goto(base)
    const cookies=page.locator('#cookie button').first()
    if(await cookies.isVisible()) await cookies.click()
    const checkSide=async()=>{
      if(side) assert.equal(await page.locator('#column-'+side+' [data-ocf]').count(),1)
      assert.equal(await toggle.count(),1)
    }
    await checkSide()
    await stock.check()
    await total(100)
    await guide.click()
    await toggle.press('Enter')
    assert.ok(await grid.isHidden() && await guide.isHidden() && await page.locator('.ocf-apply').isHidden())
    assert.ok(await page.locator('b[data-total]').isVisible())
    assert.equal(await toggle.getAttribute('aria-expanded'),'false')
    await toggle.press('Space')
    assert.ok(await stock.isChecked())
    assert.equal(await guide.getAttribute('aria-pressed'),'true')
    const steps=await grid.locator(':scope > div').count()
    assert.ok(steps>4)
    for(let i=1;i<steps;i++){
      await page.locator('[data-next]').click()
      assert.ok(await grid.locator(':scope > div').nth(i).isVisible(),'step '+(i+1))
    }
    await guide.click()
    await page.locator('.ocf-apply').click()
    await page.waitForURL(/ocf_stock/)
    await total(100)
    await checkSide()
    const ids=()=>page.locator('#product-list input[name=product_id]').evaluateAll(list=>list.map(el=>+el.value))
    const expected=Array.from({length:1500},(_,i)=>1500-i).filter(i=>i%12===0 && i%5).slice(0,10).map(i=>10000+i)
    assert.deepEqual(await ids(),expected)
    await toggle.click()
    await page.reload()
    assert.ok(await grid.isHidden())
    await toggle.click()
    for(const width of [1440,1024,768,390,320]){
      await page.setViewportSize({width,height:900})
      await page.waitForTimeout(180)
      const open=page.locator('.ocf-open')
      if(await open.isVisible()){
        await open.click()
        assert.equal(await toggle.count(),0)
        await page.keyboard.press('Escape')
      } else {
        await checkSide()
        const overflow=await page.locator('.ocf-form').evaluate(el=>el.scrollWidth-el.clientWidth)
        assert.ok(overflow<=2,'overflow '+width+' '+overflow)
      }
    }
    await page.locator('.ocf-open').click()
    await stock.uncheck()
    await total(125)
    await page.locator('.ocf-apply').click()
    await page.waitForURL(url=>!url.searchParams.has('ocf_stock'))
    await page.setViewportSize({width:1440,height:900})
    await toggle.waitFor()
    await checkSide()
    await total(125)
    assert.deepEqual(errors,[])
    console.log(port,'PASS fold, wizard, reload, mobile AJAX, desktop column, product IDs')
  }finally{await page.close()}
}
;(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH})
 try { for(const a of process.argv.slice(2)) {
   try{await test(browser,...a.split(','))}catch(e){console.error(a,e.message.slice(0,300),e.stack.match(/fold.cjs:\d+/)?.[0]);process.exitCode=1}
 } }
 finally {await browser.close()}
})()
