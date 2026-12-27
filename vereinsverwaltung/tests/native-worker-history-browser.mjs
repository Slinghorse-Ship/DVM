import assert from 'node:assert/strict';
import {readFile,mkdir} from 'node:fs/promises';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const fixture=JSON.parse(await readFile(process.env.DVM_WORKER_HISTORY_FIXTURE,'utf8'));
const browser=await chromium.launch({executablePath:'/usr/bin/chromium'});let checks=0,gets=0,posts=0;
const check=(ok,label)=>{assert(ok,label);checks++;console.log('PASS '+label);};
try{
 for(const javascript of [true,false]){
  const context=await browser.newContext({javaScriptEnabled:javascript,hasTouch:true,viewport:{width:390,height:950}}),external=[],errors=[];
  await context.route('**/*',route=>new URL(route.request().url()).origin===fixture.origin?route.continue():(external.push(route.request().url()),route.abort()));
  const page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));page.on('request',request=>{if(request.method()==='POST')posts++;if(request.method()==='GET'&&new URL(request.url()).searchParams.has('worker_state'))gets++;});
  await page.goto(fixture.origin+'/own-test-enter?role=admin');await page.goto(fixture.origin+'/vereinsverwaltung/?view=website&tab=integrations#worker-heading');
  const panel=page.locator('#worker-history');
  const waitForCount=async text=>panel.locator('[data-worker-count]').filter({hasText:text}).waitFor({state:'visible'});
  await waitForCount('43 Läufe · Seite 1 von 8');
  check(await panel.locator('[data-worker-run]').count()===6,'bounded real own operational originals JS='+javascript);check((await panel.innerText()).includes('43 Läufe · Seite 1 von 8'),'actual own complete count and bounded page JS='+javascript);
  check(await panel.getByRole('table',{name:'Letzte Hintergrundläufe · deutsche Ortszeit (MEZ/MESZ)'}).count()===1,'actual history keeps accessible table semantics JS='+javascript);
  check((await panel.innerText()).includes('Tarifabrechnung')&&(await panel.innerText()).includes('Presseversand'),'actual billing and press jobs have their own correct labels JS='+javascript);check((await panel.locator('[data-worker-run="'+fixture.data.rejected+'"]').innerText()).includes('Prüfen'),'actual rejected mail response is visibly flagged for review JS='+javascript);
  check(await panel.locator('time').evaluateAll(nodes=>nodes.length>=6&&nodes.every(n=>/\+0[12]:00$/.test(n.dateTime)&&/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2}$/.test(n.innerText))),'German time and explicit offset JS='+javascript);
  check((await panel.locator('[data-worker-run="'+fixture.data.rejected+'"] .worker-hint').innerText()).includes('Zustellung abgelehnt'),'rejected mail explains next step JS='+javascript);
  for(const width of [1440,820,390,320])for(const zoom of [1,2]){
   await page.setViewportSize({width,height:950});await page.evaluate(value=>document.documentElement.style.zoom=String(value),zoom);
   check(await panel.evaluate(node=>{const r=node.getBoundingClientRect();return r.left>=-1&&r.right<=innerWidth+1&&node.scrollWidth<=node.clientWidth+1;}),'actual operational panel fits '+width+' zoom='+zoom+' JS='+javascript);
   check(await panel.locator('select,button,.worker-history-pages a').evaluateAll(nodes=>nodes.every(node=>{const r=node.getBoundingClientRect();return r.height>=44&&r.left>=-1&&r.right<=innerWidth+1;})),'actual operational controls remain reachable '+width+' zoom='+zoom+' JS='+javascript);
   check(await panel.locator('caption').evaluate(node=>{const r=node.getBoundingClientRect(),table=node.closest('table').getBoundingClientRect();return r.width>=table.width*.8&&r.height<350;}),'actual history caption remains readable '+width+' zoom='+zoom+' JS='+javascript);
   if(width===320&&zoom===2&&process.env.DVM_BROWSER_ARTIFACT_DIR){await mkdir(process.env.DVM_BROWSER_ARTIFACT_DIR,{recursive:true,mode:0o700});await panel.screenshot({path:process.env.DVM_BROWSER_ARTIFACT_DIR+'/worker-history-js-'+javascript+'.png'});}
  }
  await page.evaluate(()=>document.documentElement.style.zoom='1');await panel.getByRole('link',{name:'Weitere',exact:true}).tap();await waitForCount('Seite 2 von 8');check((await panel.innerText()).includes('Seite 2 von 8')&&await panel.locator('[data-worker-run]').count()===6,'real own next page keeps bounded original rows JS='+javascript);check(new URL(page.url()).searchParams.get('worker_page')==='2','translated manager history URL retains original page JS='+javascript);
  const form=panel.locator('form');await form.locator('[name=worker_state]').selectOption('review');await form.getByRole('button',{name:'Anzeigen',exact:true}).tap();await waitForCount('27 Läufe');check((await panel.innerText()).includes('27 Läufe · Seite 1 von 5'),'actual own review filter counts rejected failed and stale runs JS='+javascript);check(new URL(page.url()).searchParams.get('worker_state')==='review','actual manager filter preserves original operational state JS='+javascript);await panel.getByRole('link',{name:'Weitere',exact:true}).tap();await waitForCount('Seite 2 von 5');check((await panel.innerText()).includes('Seite 2 von 5')&&new URL(page.url()).searchParams.get('worker_state')==='review','actual page retains selected review filter JS='+javascript);
  await panel.locator('[name=worker_state]').selectOption('running');await panel.getByRole('button',{name:'Anzeigen',exact:true}).tap();await waitForCount('1 Lauf');check((await panel.innerText()).includes('1 Lauf · Seite 1 von 1')&&await panel.locator('[data-worker-run]').count()===1,'only one genuinely fresh own active run remains JS='+javascript);
  await panel.getByRole('link',{name:'Alle Läufe anzeigen'}).tap();
  await panel.getByRole('link',{name:'Nur mit Prüfhinweis (27)'}).tap();
  await waitForCount('27 Läufe');
  check((await panel.innerText()).includes('Vor einem erneuten Versand den Empfang klären')&&new URL(page.url()).searchParams.get('worker_state')==='review','quick filter shows uncertain delivery guidance JS='+javascript);
  for(let i=0;i<4;i++){
   await panel.getByRole('link',{name:'Weitere',exact:true}).tap();
   await waitForCount('Seite '+(i+2)+' von 5');
  }
  check((await panel.innerText()).includes('Seit über 15 Minuten ohne Abschluss'),'long running tasks explained on last page JS='+javascript);
  check(external.length===0&&errors.length===0,'operational browsing has no external requests or script errors JS='+javascript);await context.close();
 }
 const reader=await browser.newContext();await reader.route('**/*',route=>new URL(route.request().url()).origin===fixture.origin?route.continue():route.abort());const page=await reader.newPage();await page.goto(fixture.origin+'/own-test-enter?role=reader');const denied=await reader.request.get(fixture.origin+'/vereinsverwaltung/?view=website&tab=integrations&worker_page=2');check(denied.status()===403&&!((await denied.text()).includes('data-worker-run')),'actual personally authenticated reader is denied the operational backend');await reader.close();check(posts===0,'all filtering and paging issue no business POST');console.log(JSON.stringify({suite:'native-worker-history-browser',checks,gets,posts,viewport_states:16,external_actions:0}));
}finally{await browser.close();}
