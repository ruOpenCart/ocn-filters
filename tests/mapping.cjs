// Disposable localhost shop only. Requires landing_admin.py.
const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
if (process.env.OCF_DISPOSABLE !== '1') process.exit(2)
async function test(browser,port,lang) {
  const page=await browser.newPage({viewport:{width:1728,height:1266}})
  try {
    page.setDefaultTimeout(12000)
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
    await page.locator('[data-tools]').click()
    const panel=page.locator('#ocf-batch')
    const set=(key,value)=>panel.locator('[name='+key+']').selectOption(value)
    await set('kind','map')
    await set('map_language',lang==='ru-ru'?'2':'1')
    await set('map_category','8003')
    await set('map_attribute','805')
    await set('map_group','801')
    const silk=panel.locator('[data-matches] label').filter({hasText:'Silk (5)'}).locator('select')
    await silk.waitFor()
    if(process.env.OCF_SUGGEST) assert.equal(await silk.inputValue(),process.env.OCF_SUGGEST==='none'?'':process.env.OCF_SUGGEST)
    await silk.selectOption('811')
    await panel.locator('form [type=submit]').click()
    await panel.locator('[data-review-batch]').waitFor()
    assert.ok(await panel.locator('[data-apply]').isDisabled())
    assert.equal(await panel.locator('[data-results] li').count(),5)
    if(process.env.OCF_SHOT && lang==='ru-ru'){
      await page.mouse.move(2,2)
      await panel.evaluate(el=>el.scrollIntoView({behavior:'instant',block:'start'}))
      await page.screenshot({path:process.env.OCF_SHOT})
    }
    await silk.selectOption('812')
    assert.ok(await panel.locator('[data-review-batch]').isHidden())
    assert.deepEqual(errors,[])
    console.log(port,'PASS mapping UI, preview, reset')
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
