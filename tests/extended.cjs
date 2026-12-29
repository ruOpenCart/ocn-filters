// Chromium on an extended.sql store with the c8004 profile saved.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
async function test(browser, port, lang) {
  const page = await browser.newPage({viewport:{width:390,height:844}})
  try {
    page.setDefaultTimeout(15000)
    const errors = []
    page.on('pageerror', e => errors.push(e.message))
    await page.route('**/*', r => new URL(r.request().url()).hostname === 'localhost' ? r.continue() : r.abort())
    const base = 'http://localhost:' + port + '/index.php?route=product/category&language=' + lang + '&path=8004&sort=p.model&order=ASC&limit=25'
    const total = n => page.waitForFunction(n => document.querySelector('b[data-total]')?.textContent === String(n), n)
    const open = async () => {
      await page.locator('.ocf-open').click()
      const more = page.locator('.ocn-facet-more[aria-expanded=false]')
      if (await more.isVisible()) await more.click()
    }
    await page.goto(base)
    await open()
    const list = page.locator('.ocf-group[aria-label=Sizes]')
    assert.equal(await list.locator('label:visible').count(),6)
    await list.locator('.ocf-more').click()
    assert.equal(await list.locator('label:visible').count(),12)
    await list.locator('.ocf-search').fill('65')
    assert.equal(await list.locator('label:visible').count(),1)
    await list.locator('.ocf-search').fill('')
    await page.locator('[name=ocf_a806_from]').fill('1.5')
    await page.locator('[name=ocf_a806_to]').fill('1.5')
    await total(2)
    await page.locator('input[value="8201"]').check()
    await total(1)
    assert.ok(await page.locator('input[value="8302"]').isDisabled())
    await page.locator('input[value="8301"]').check()
    await total(1)
    await page.locator('.ocf-apply').click()
    await page.waitForURL(/ocf_o806=8301/)
    await page.waitForFunction(()=>document.querySelector('#product-list input[name=product_id]')?.value==='20001')
    assert.equal(await page.locator('#product-list input[name=product_id]').count(),1)
    await page.goto(base+'&ocf_o804=8201&ocf_o806=8302')
    await total(0)
    const chip = page.locator('.ocf-chips a').filter({hasText:'Size · L'})
    await chip.click()
    await total(1)
    assert.deepEqual(errors,[])
    console.log(port,'PASS list, search, range, available combinations, remove from empty result')
  } finally { await page.close() }
}
;(async () => {
  const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH })
  try {
    for (const arg of process.argv.slice(2)) {
      try { await test(browser, ...arg.split(',')) } catch (e) { console.error(arg, e.stack.slice(0,620)); process.exitCode = 1 }
    }
  } finally { await browser.close() }
})()
