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
    assert.equal(await stats.locator('[data-toggle-stats]').evaluate(el=>el.value),'1')
    await stats.locator('summary').click()
    const panel=page.locator('#ocf-batch')
    const find=s=>panel.locator(s)
    await find('summary').click()
    await find('[name=kind]').selectOption('rules')
    await find('[name=category]').selectOption('8002')
    await find('[name=language]').selectOption(lang==='ru-ru'?'2':'1')
    await find('[data-axis]').selectOption('brand')
    await find('[data-add-axis]').click()
    assert.equal(await find('[name=axes]').inputValue(),'ocf_brand=*')
    await find('[name=slug]').fill('laptops-{id}')
    await find('[name=title]').fill('{category} · {name}')
    await find('[name=meta]').fill('{name} · {count}')
    await find('[type=submit]').click()
    await find('[data-review-batch]').waitFor()
    assert.equal(await find('[data-results] li').count(),3)
    if (process.env.OCF_SHOT && lang==='ru-ru') await panel.screenshot({path:process.env.OCF_SHOT})
    await page.setViewportSize({width:320,height:720})
    await page.waitForFunction(()=>{const el=document.querySelector('#ocf-batch');return el.scrollWidth<=el.clientWidth+2})
    assert.deepEqual(errors,[])
    console.log(port,'PASS report and automatic preview')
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
