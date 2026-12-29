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
    const panel=page.locator('#ocf-batch')
    const find=s=>panel.locator(s)
    await find('summary').focus()
    await page.keyboard.press('Enter')
    await find('[data-read=inspect]').click()
    await find('[data-results] li').filter({hasText:'100/1500'}).first().waitFor()
    await find('[name=kind]').waitFor({state:'visible'})
    await page.waitForFunction(()=>!document.querySelector('#ocf-batch').hasAttribute('aria-busy'))
    await find('[name=category]').selectOption('8002')
    await find('[name=language]').selectOption(lang==='ru-ru'?'2':'1')
    await find('[name=axes]').fill(lang==='ru-ru'?'ocf_brand=8101:Бренд А,8102:Бренд Б\nocf_o804=8201:Красный,8202:Синий':'ocf_brand=8101:A,8102:B\nocf_o804=8201:Red,8202:Blue')
    await find('[type=submit]').click()
    await find('[data-review-batch]').waitFor()
    assert.equal(await find('[data-results] li').count(),4)
    assert.ok(await find('[data-apply]').isDisabled())
    if(process.env.OCF_SHOT && lang==='ru-ru') await panel.screenshot({path:process.env.OCF_SHOT})
    for (const width of [1440,768,390,320]) {
      await page.setViewportSize({width,height:880})
      await page.evaluate(async()=>{ await new Promise(requestAnimationFrame);await Promise.all(document.getAnimations().filter(a=>a.effect.getTiming().iterations===1).map(a=>a.finished.catch(()=>{}))) })
      assert.ok(await panel.evaluate(el=>el.clientWidth>=Math.min(250,window.innerWidth-70)), 'width '+width+' '+await panel.evaluate(el=>el.clientWidth))
      assert.ok(await panel.evaluate(el=>el.scrollWidth<=el.clientWidth+2),'panel '+width+' '+await panel.evaluate(el=>[el.scrollWidth,el.clientWidth,...[...el.querySelectorAll('*')].filter(n=>n.getBoundingClientRect().right>el.getBoundingClientRect().right).map(n=>n.tagName+' '+n.className).slice(0,4)]))
    }
    await find('[type=checkbox]').check()
    assert.ok(await find('[data-apply]').isEnabled())
    await find('[name=kind]').selectOption('assign')
    assert.ok(await find('[data-review-batch]').isHidden())
    await find('[type=file]').setInputFiles({name:'assign.csv',mimeType:'text/csv',buffer:Buffer.from('product_id;filter_id\n10001;811\n10001;812')})
    await find('[type=submit]').click()
    await find('[data-review-batch]').waitFor()
    assert.equal(await find('[data-results] li').count(),2)
    await find('[name=kind]').selectOption('undo')
    await find('option:disabled').first().waitFor({state:'attached'})
    assert.deepEqual(errors,[])
    console.log(port,'PASS diagnostics, keyboard, template, file, history, 320–1440')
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
