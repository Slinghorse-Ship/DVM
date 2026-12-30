import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(0,'utf8'));const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,posts=0,states=0;const check=(ok,label)=>{if(!ok)throw new Error(label);checks++;};const route=(extra={})=>f.origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'inventory',tab:'loans',...extra}).toString();
try{
 for(const role of ['admin','reader'])for(const js of [true,false]){
  const context=await browser.newContext({viewport:{width:390,height:1000},hasTouch:true,javaScriptEnabled:js});await context.route('**/*',r=>new URL(r.request().url()).origin===f.origin?r.continue():r.abort('blockedbyclient'));
  const p=await context.newPage();p.setDefaultTimeout(15000);const errors=[];p.on('pageerror',e=>errors.push(e.message));p.on('request',r=>{if(r.method()==='POST')posts++;});await p.goto(f.origin+'/own-test-enter?role='+role);await p.goto(route());await p.waitForLoadState('load');const panel=()=>p.locator('#inventory-loan-catalogue');
  check(await panel().locator('[data-inventory-loan]').count()===6&&(await panel().innerText()).includes('503 Ausleihen · Seite 1 von 84'),'actual '+role+' loan catalogue reads six of all originals');
  for(const width of [320,390,820])for(const scale of [1,2]){states++;await p.setViewportSize({width,height:1000});await p.evaluate(s=>document.documentElement.style.fontSize=s===2?'200%':'100%',scale);await p.waitForTimeout(100);check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'actual loan cards fit '+role+'/'+js+'/'+width+'/'+scale);check((await panel().locator('.manager-pager button').first().boundingBox()).height>=44,'actual loan page has touch height');}
  await p.setViewportSize({width:390,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='100%');await Promise.all([p.waitForURL(u=>u.searchParams.get('loan_page')==='84'),p.locator('.manager-pager button[name=loan_page][value="84"]').first().tap()]);await p.waitForFunction(()=>document.querySelector('[data-inventory-loan-summary]')?.textContent.includes('Seite 84 von 84'));check(await panel().locator('[data-inventory-loan]').count()===5&&(await panel().innerText()).includes('AUS-000001'),'last counted page reaches whole first loan original');
  await Promise.all([p.waitForNavigation({waitUntil:'load'}),panel().locator('[data-inventory-loan] a').last().tap()]);await p.waitForFunction(()=>!document.querySelector('#inventory-loan-catalogue')&&new URL(location.href).searchParams.has('loan'));
  const summary=p.locator('[data-loan-summary]'),history=p.locator('[data-loan-history]');
  check(new URL(p.url()).searchParams.get('loan_page')==='84'&&(await summary.innerText()).includes('AUS-000001')
    &&(await summary.innerText()).includes('Whole original agreement '.repeat(75).trim()),
    'selected original retains the whole agreement on the last page');
  if(await history.getAttribute('open')===null)await history.locator(':scope > summary').tap();
  const cancelled=history.locator('article').filter({hasText:'Whole original deliberate cancellation'});
  check(await cancelled.count()===1&&await cancelled.isVisible()
    &&(await cancelled.innerText()).includes('Whole original deliberate cancellation'),
    'actual stored cancellation is visible in the selected original history');
  await Promise.all([p.waitForNavigation({waitUntil:'load'}),p.getByRole('link',{name:'Zur Ausleihliste',exact:true}).tap()]);await p.waitForFunction(()=>document.querySelector('[data-inventory-loan-summary]')?.textContent.includes('Seite 84 von 84'));check(await panel().locator('[data-inventory-loan]').count()===5,'existing original return keeps exact counted page');
  await panel().locator('input[type=text][name=q]').fill('AUS-000503');await Promise.all([p.waitForNavigation({waitUntil:'load'}),panel().getByRole('button',{name:'Filtern',exact:true}).tap()]);await p.waitForFunction(()=>document.querySelector('[data-inventory-loan-summary]')?.textContent.includes('1 Ausleihen'));check(await panel().locator('[data-inventory-loan]').count()===1&&await panel().locator('[data-inventory-loan="'+f.data.issued+'"]').count()===1&&await panel().locator('input[type=text][name=q]').inputValue()==='AUS-000503','literal original loan number filter retains exact input and selected record');
  await p.goto(route({state:'overdue'}));check(await panel().locator('[data-inventory-loan="'+f.data.issued+'"]').count()===1&&(await panel().innerText()).includes('1 Ausleihen'),'actual overdue filter uses original issued date and count');
  await p.goto(route({state:'open'}));check(await panel().locator('[data-inventory-loan]').count()===2&&await panel().locator('[data-inventory-loan="'+f.data.reserved+'"]').count()===1,'actual open filter contains original issued and reserved records');
  check(errors.length===0,'actual loan catalogue has no script errors');await context.close();
 }
 check(posts===0,'loan catalogue and original reads change no stock or loan');console.log(JSON.stringify({browser_checks:checks,actual_posts:posts,viewport_states:states,external_actions:0}));
}finally{await browser.close();}
