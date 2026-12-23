import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(0,'utf8'));const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,posts=0,states=0;const check=(ok,label)=>{if(!ok)throw new Error(label);checks++;};const route=(extra={})=>f.origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'inventory',tab:'items',...extra}).toString();
try{
 for(const role of ['admin','reader'])for(const js of [true,false]){
  const context=await browser.newContext({viewport:{width:390,height:1000},hasTouch:true,javaScriptEnabled:js});await context.route('**/*',r=>new URL(r.request().url()).origin===f.origin?r.continue():r.abort('blockedbyclient'));
  const p=await context.newPage();p.setDefaultTimeout(30000);
  await p.addInitScript(()=>{
   document.addEventListener('manager:mounted',()=>window.stockReady=true);
   document.addEventListener('manager:module-error',e=>console.error('Module failed',e.detail.module));
  });
  const errors=[];p.on('pageerror',e=>errors.push(e.message));p.on('request',r=>{if(r.method()==='POST')posts++;});await p.goto(f.origin+'/own-test-enter?role='+role);await p.goto(route());await p.waitForLoadState('load');const panel=()=>p.locator('#inventory-item-catalogue');
  check(await panel().locator('[data-inventory-original]').count()===6&&(await panel().innerText()).includes('1002 Gegenstände · Seite 1 von 167'),'actual '+role+' inventory reads six of all active originals');
  for(const width of [320,390,820])for(const scale of [1,2]){states++;await p.setViewportSize({width,height:1000});await p.evaluate(s=>document.documentElement.style.fontSize=s===2?'200%':'100%',scale);await p.waitForTimeout(100);check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'actual stock cards fit '+role+'/'+js+'/'+width+'/'+scale);check((await panel().locator('.manager-pager button').first().boundingBox()).height>=44,'actual inventory page has touch height');}
  await p.setViewportSize({width:390,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='100%');await Promise.all([p.waitForURL(u=>u.searchParams.get('item_page')==='167'),p.locator('.manager-pager button[name=item_page][value="167"]').first().tap()]);await p.waitForFunction(()=>document.querySelector('[data-inventory-item-summary]')?.textContent.includes('Seite 167 von 167'));check(await panel().locator('[data-inventory-original]').count()===6&&await panel().locator('[data-inventory-original="'+f.data.last+'"]').count()===1,'last exact page reaches original final serial without whole item bodies');
  await Promise.all([p.waitForNavigation({waitUntil:'load'}),panel().locator('[data-inventory-original="'+f.data.last+'"] a').tap()]);await p.waitForFunction(()=>!document.querySelector('#inventory-item-catalogue')&&new URL(location.href).searchParams.has('item'));check(new URL(p.url()).searchParams.get('item')===f.data.last&&new URL(p.url()).searchParams.get('item_page')==='167','actual selected whole original keeps final page context');
  await Promise.all([p.waitForNavigation({waitUntil:'load'}),p.getByRole('link',{name:'Zur Gegenstandsliste',exact:true}).tap()]);await p.waitForFunction(()=>document.querySelector('[data-inventory-item-summary]')?.textContent.includes('Seite 167 von 167'));check(await panel().locator('[data-inventory-original="'+f.data.last+'"]').count()===1,'explicit original return keeps exact final inventory page');
  // The returned server HTML can be visible before deferred search handlers are mounted.
  if(js)await p.waitForFunction(()=>window.stockReady&&!document.querySelector('#main[aria-busy]'));
  await panel().locator('input[type=text][name=q]').fill('%_! ä🙂');if(js){
   await p.waitForFunction(()=>document.querySelector('[data-inventory-item-summary]')?.textContent.includes('1 Gegenstände · Seite 1 von 1'));
  }else{await Promise.all([p.waitForNavigation({waitUntil:'load'}),panel().getByRole('button',{name:'Anzeigen',exact:true}).tap()]);}
  check(await panel().locator('[data-inventory-original]').count()===1&&await panel().locator('input[type=text][name=q]').inputValue()==='%_! ä🙂','real live or explicit Unicode serial search keeps exact text and resets counted page');
  await p.goto(route({status:'archived'}));check(await panel().locator('[data-inventory-original]').count()===1&&(await panel().innerText()).includes('1 Gegenstände · Seite 1 von 1'),'native archive filter reaches original inactive item');
  await p.goto(route({status:'low'}));check(await panel().locator('[data-inventory-original]').count()===6&&(await panel().innerText()).includes('Unter Mindestbestand'),'native low stock filter preserves original status selection');
  check(errors.length===0,'actual inventory catalogue has no script errors');await context.close();
 }
 check(posts===0,'complete stock navigation makes no inventory or monetary writes');console.log(JSON.stringify({browser_checks:checks,actual_posts:posts,viewport_states:states,external_actions:0}));
}finally{await browser.close();}
