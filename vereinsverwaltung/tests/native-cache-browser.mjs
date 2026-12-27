import {readFile,writeFile,mkdir} from 'node:fs/promises';
import assert from 'node:assert/strict';
const f=JSON.parse(await readFile(process.env.DVM_EDITORIAL_WORKFLOW_FIXTURE,'utf8'));
if(!/^http:\/\/127\.0\.0\.1:[0-9]+$/.test(f.origin))throw new Error('Own loopback fixture required.');
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||'/usr/bin/chromium',args:['--no-sandbox']});
const sizes=[[320,720],[390,844],[820,1180],[1440,1000],[844,390],[1180,820]],artifacts=process.env.DVM_CACHE_ARTIFACTS||f.root;await mkdir(artifacts,{recursive:true});let checks=0,states=0,external=0;const errors=[];
const endpoint=f.origin+'/vereinsverwaltung/?view=settings&tab=cache';
function check(ok,label){assert.ok(ok,label);++checks;}
async function client(js=true,viewport={width:390,height:844},role='admin'){
 const context=await browser.newContext({javaScriptEnabled:js,viewport});await context.route('**/*',route=>{if(new URL(route.request().url()).origin!==f.origin){++external;return route.abort();}return route.continue();});
 const entry=await context.request.get(f.origin+'/own-test-enter?role='+role,{maxRedirects:0});assert.equal(entry.status(),303);const page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));return {context,page};
}
try{
 for(const js of[true,false]){const {context,page}=await client(js);const response=await page.goto(endpoint,{waitUntil:'networkidle'});check(response.status()===200,'actual authenticated cache page');if(!await page.locator('[data-cache-panel]').count()){await writeFile(artifacts+'/cache-missing-panel.txt',await page.locator('body').innerText());throw new Error('Cache panel missing: '+(await page.locator('body').innerText()).slice(-1300));}await page.locator('[data-cache-panel]').waitFor();for(const[width,height]of sizes)for(const font of[16,32]){
  await page.setViewportSize({width,height});await page.evaluate(font=>document.documentElement.style.fontSize=font+'px',font);
  const state=await page.evaluate(()=>{const panel=document.querySelector('[data-cache-panel]');return {fits:document.documentElement.scrollWidth<=innerWidth+1,rows:panel.querySelectorAll('article').length,closed:!panel.querySelector('details').open,secret:panel.textContent.includes('SECRET-CACHE-VALUE'),error:/Fatal error:|SQLSTATE\[|Stack trace:/.test(document.body.innerText),targets:[...panel.querySelectorAll('button,a,summary,input:not([type="hidden"]),select')].filter(node=>node.getClientRects().length).map(node=>({text:node.textContent.trim(),width:node.getBoundingClientRect().width,height:node.getBoundingClientRect().height}))};});
  if(!state.fits){await page.screenshot({path:artifacts+'/cache-overflow.png',fullPage:true});await writeFile(artifacts+'/cache-overflow.json',JSON.stringify(await page.evaluate(()=>[...document.querySelectorAll('body *')].filter(node=>node.getBoundingClientRect().right>innerWidth+1&&node.getBoundingClientRect().width>0).map(node=>({tag:node.tagName,cls:node.className,text:node.textContent.slice(0,80),width:node.getBoundingClientRect().width,right:node.getBoundingClientRect().right}))),null,2));}
  check(state.fits,'actual cache fits '+[width,height,font,js]);check(state.rows===10&&state.closed,'bounded 10 entries with advanced controls closed');check(!state.secret&&!state.error,'actual cache exposes no value or runtime error');for(const target of state.targets)check(target.width>=43&&target.height>=43,'touch target '+target.text);
  await page.locator('[data-cache-panel] details summary').click();check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'expanded marking controls fit '+[width,height,font,js]);
  const targets=await page.locator('[data-cache-panel] details input:not([type=hidden]),[data-cache-panel] details button').evaluateAll(nodes=>nodes.map(node=>({w:node.getBoundingClientRect().width,h:node.getBoundingClientRect().height})));for(const target of targets)check(target.w>=43&&target.h>=43,'expanded marking controls have touch size');
  await page.evaluate(()=>document.querySelector('[data-cache-panel] details').open=false);if(width===390&&height===844&&font===16&&js)await page.screenshot({path:artifacts+'/cache-phone.png',fullPage:true});++states;
 }await context.close();}
 console.log('PASS '+states+' actual protected cache layouts, six viewport sizes,16/32px fonts,JavaScript and no JavaScript');
 const {context,page}=await client();await page.goto(endpoint,{waitUntil:'networkidle'});const csrf=await page.locator('[data-cache-panel] input[name=csrf]').first().inputValue();
 const snapshot=await context.request.get(endpoint+'&cache_json=1');check(snapshot.status()===200&&(await snapshot.json()).rows.length===10,'actual protected JSON listing is bounded');
 const bad=await context.request.post(endpoint,{headers:{Accept:'application/json'},form:{action:'cache-clear',csrf:'wrong'}});check(bad.status()===403,'actual CSRF failure cannot clear cache');
 await page.getByRole('link',{name:'Weitere',exact:true}).click();await page.locator('[data-cache-panel] nav').filter({hasText:'Seite 2 von 5'}).waitFor();check((await page.locator('[data-cache-panel] nav').innerText()).includes('Seite 2 von 5'),'actual next page reaches separate metadata originals');await page.goto(endpoint+'&cache_page=5');check(await page.locator('[data-cache-panel] article').count()===5,'actual final page reaches the remaining originals');
 await page.goto(endpoint);await page.locator('[data-cache-panel] article').first().getByRole('button',{name:'Entfernen',exact:true}).click();await page.locator('[data-cache-panel]').waitFor();const removed=await context.request.get(endpoint+'&cache_json=1');check((await removed.json()).entries===44,'actual individual button removes exactly one cached entry');
 await page.locator('[data-cache-panel] details summary').click();await page.getByLabel('Markierung',{exact:true}).fill('own-browser-tag:0');await page.locator('[data-cache-panel] details').getByRole('button',{name:'Entfernen',exact:true}).click();await page.locator('[data-cache-panel]').waitFor();const tagged=await context.request.get(endpoint+'&cache_json=1');check((await tagged.json()).entries===43,'actual marking form invalidates exactly its selected original tag');
 const publicOriginal=await context.request.get(f.origin+'/cache-source');check(publicOriginal.status()===200&&(await publicOriginal.text()).includes('Own exact unchanged public content'),'actual published site uses its current native source');
 const websiteSnapshot=await context.request.get(endpoint+'&cache_json=1&namespace=website-html');const websiteData=await websiteSnapshot.json();check(websiteSnapshot.status()===200&&websiteData.total===1&&websiteData.rows[0].namespace==='website-html','actual protected API confirms one website cache entry in the current runtime');
 await page.goto(endpoint);await page.getByLabel('Bereich',{exact:true}).selectOption('website-html');await page.getByRole('button',{name:'Anzeigen',exact:true}).click();await page.waitForFunction(()=>document.querySelectorAll('[data-cache-panel] article').length===1);check(await page.locator('[data-cache-panel] article').count()===1,'actual website cache appears in the same administrative listing');await page.getByRole('button',{name:'Bereich leeren',exact:true}).click();await page.locator('[data-cache-panel]').waitFor();const reloadedOriginal=await context.request.get(f.origin+'/cache-source');check(reloadedOriginal.status()===200&&await reloadedOriginal.text()===await publicOriginal.text(),'actual clear regenerates byte-identical published HTML without source changes');
 const anonymous=await browser.newContext();const denied=await anonymous.request.get(endpoint+'&cache_json=1',{maxRedirects:0});check(denied.status()===303,'anonymous session cannot inspect cache metadata');await anonymous.close();
 for(const role of['reader','editor','member']){const own=await client(true,{width:390,height:844},role);const denied=await own.context.request.get(endpoint+'&cache_json=1');check(denied.status()===403,'actual '+role+' session cannot inspect technical cache');const mutation=await own.context.request.post(endpoint,{headers:{Accept:'application/json'},form:{action:'cache-clear',csrf}});check(mutation.status()===403,'actual '+role+' session cannot clear the cache');await own.context.close();}
 await context.close();
 const plain=await client(false);
 await plain.page.goto(endpoint);
 const [cleanup,redirect]=await Promise.all([
  plain.page.waitForResponse(r=>r.request().method()==='POST'&&r.request().isNavigationRequest()),
  plain.page.waitForResponse(r=>r.request().method()==='GET'&&r.request().isNavigationRequest()),
  plain.page.getByRole('button',{name:'Abgelaufene entfernen',exact:true}).click()
 ]);
 await redirect.finished();
 await plain.page.locator('[data-cache-panel]').waitFor({state:'visible'});
 check(cleanup.status()===303&&redirect.status()===200&&new URL(redirect.url()).searchParams.get('tab')==='cache'&&await plain.page.locator('[data-cache-panel]').count()===1,'actual no-JavaScript maintenance returns to the same working page');
 await plain.context.close();
 check(errors.length===0,'actual cache browser has no JavaScript errors');check(external===0,'actual cache browser makes no external provider request');const result={suite:'native-cache-browser',states,checks,external_requests:external,javascript_errors:errors,live_transport:false};await writeFile(f.data.result_file,JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify(result));
}finally{await browser.close();}
