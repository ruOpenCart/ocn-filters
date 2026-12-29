// Disposable localhost shop only. Requires landing_admin.py.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
if (process.env.OCF_DISPOSABLE !== '1') process.exit(2)
async function test(browser,port,lang) {
  const page=await browser.newPage({viewport:{width:1728,height:1266}})
  try {
    page.setDefaultTimeout(25000)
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
    await page.locator('[data-collections]').click()
    const stats=page.locator('#ocf-stats')
    await stats.locator('summary').click()
    await stats.locator('[data-toggle-stats]').waitFor()
    const toggle=stats.locator('[data-toggle-stats]')
    const csv=stats.locator('[data-stats-csv]')
    const select=stats.locator('[data-stats-category]')
    const days=stats.locator('[data-stats-days]')
    const wait=()=>stats.locator('[data-stats-csv]:enabled').waitFor()
    assert.equal(await toggle.evaluate(el=>el.value),'1')
    await toggle.click()
    try {
      await wait()
      await select.selectOption('-1')
      await wait()
      assert.equal(await stats.locator('[data-stat=hits]').textContent(),'1')
      await days.selectOption('7')
      await wait()
      assert.equal(await stats.locator('[data-stat=hits]').textContent(),'0')
      await select.selectOption('8002')
      await wait()
      const hits=Number(await stats.locator('[data-stat=hits]').textContent())
      assert.ok(hits>=2)
      assert.match(await stats.locator('[data-metric=pairs]').innerText(),/#8101/)
      const [file]=await Promise.all([page.waitForEvent('download'),csv.click()])
      assert.equal(file.suggestedFilename(),'ocn-filter-report-8002-7.csv')
      const data=await require('node:fs/promises').readFile(await file.path(),'utf8')
      assert.ok(data.startsWith('\uFEFF') && data.includes('#8101') && data.includes('#8002') && data.includes(';"7";'))
      assert.ok(!data.includes('user_token'))
      if(lang==='ru-ru' && process.env.OCF_SHOT) await stats.screenshot({path:process.env.OCF_SHOT})
      await page.setViewportSize({width:320,height:750})
      await page.waitForFunction(()=>{const el=document.querySelector('#ocf-stats');return el.scrollWidth<=el.clientWidth+2})
      assert.deepEqual(errors,[])
      console.log(port,'PASS category, dates, counters, CSV and 320px')
    } finally {
      await toggle.click()
      await csv.waitFor({state:'hidden'})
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
