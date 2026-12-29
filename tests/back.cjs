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
  const stock = page.locator('[name=ocf_stock]')
  try{
    page.setDefaultTimeout(12000)
    await page.goto(base)
    const cookies=page.locator('#cookie button').first()
    if(await cookies.isVisible()) await cookies.click()
    await total(125)
    let requests=0
    page.on('request',r=>{if(r.url().includes('filters.preview'))requests++})
    const times=[]
    const modern=await page.locator('.ocf-redo').count()
    for(let i=0;i<11;i++){
      await stock.check()
      await total(100)
      const duration=await stock.evaluate(input=>new Promise((resolve,reject)=>{
        const form=input.form
        const complete=()=>!form.hasAttribute('aria-busy') && form.querySelector('b[data-total]').textContent==='125'
        const start=performance.now()
        const timeout=setTimeout(()=>{
          observer.disconnect()
          reject(new Error('Counters did not return to the applied selection'))
        },12000)
        const check=()=>{
          if(!complete()) return
          clearTimeout(timeout)
          observer.disconnect()
          resolve(performance.now()-start)
        }
        const observer=new MutationObserver(check)
        observer.observe(form,{attributes:true,childList:true,subtree:true})
        input.click()
        check()
      }))
      times.push(duration)
    }
    assert.equal(requests,modern?11:22)
    assert.deepEqual(errors,[])
    const sorted=times.slice(1).sort((a,b)=>a-b)
    console.log(port,modern?'1.17':'1.16',requests,'requests, return median ms',((sorted[4]+sorted[5])/2).toFixed(2))
  }finally{await page.close()}
}
;(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH})
 try { for(const a of process.argv.slice(2)) {
   try{await test(browser,...a.split(','))}catch(e){console.error(a,e.message.slice(0,300),e.stack.match(/back.cjs:\d+/)?.[0]);process.exitCode=1}
 } }
 finally {await browser.close()}
})()
