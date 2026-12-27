import assert from 'node:assert/strict';
import {writeFile} from 'node:fs/promises';
const chunks=[];for await(const part of process.stdin)chunks.push(part);const f=JSON.parse(Buffer.concat(chunks).toString());assert.match(f.origin,/^http:\/\/127\.0\.0\.1:[0-9]+$/);
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||'/usr/bin/chromium',args:['--no-sandbox']});
let checks=0,views=0,external=0,savedDrafts=0,profiles=0,activePage;const errors=[];const check=(ok,label)=>{assert.ok(ok,label);checks++;};
const base=f.origin+'/vereinsverwaltung/';
const smoke=process.env.DVM_RELEASE_INTERFACE_SMOKE==='1';
const locales=smoke?['en']:['de','en'],javascriptModes=smoke?[true]:[true,false];
const routes=smoke?(process.env.DVM_RELEASE_INTERFACE_TECHNICAL==='1'?['view=website&tab=technical&model_kind=field&model_new=1','view=website&tab=technical&model_kind=template&model_new=1','view=press']:['view=press']):['view=press','view=website&tab=overview','view=website&tab=pages','view=website&tab=news','view=website&tab=events','view=website&tab=navigation','view=website&tab=technical','view=website&tab=technical&model_kind=field&model_new=1','view=website&tab=technical&model_kind=template&model_new=1','view=chat','view=newsletter&tab=recipients','view=newsletter&tab=design',...['calendar','inventory','chat','website','press','year-end'].map(topic=>'view=help&help_topic='+topic)];
async function fit(page,route){
 const handle=await page.evaluateHandle(()=>[...document.querySelectorAll('main,main *')].map(el=>({el,size:parseFloat(getComputedStyle(el).fontSize),inline:el.style.fontSize})));
 try{for(const width of [390,820])for(const scale of [1,2]){
  await page.setViewportSize({width,height:1024});await page.evaluate(([rows,scale])=>{for(const row of rows)row.el.style.fontSize=row.size*scale+'px';},[handle,scale]);
  const overflow=await page.evaluate(()=>({actual:document.documentElement.scrollWidth,width:innerWidth}));
  if(overflow.actual>overflow.width+2)console.log(JSON.stringify({release_overflow:route,width,scale,nodes:await page.locator('main *').evaluateAll(nodes=>nodes.filter(el=>el.getClientRects().length&&el.getBoundingClientRect().right>innerWidth+2).slice(0,12).map(el=>({tag:el.tagName,cls:el.className,width:el.getBoundingClientRect().width})))}));
  check(overflow.actual<=overflow.width+2,'phone/tablet and 200% fit '+route+' '+width+' '+scale);
  const targets=await page.locator('main button,main .btn,main summary,main input:not([type=hidden]):not([type=checkbox]):not([type=radio]),main select').evaluateAll(nodes=>nodes.filter(el=>el.getClientRects().length&&getComputedStyle(el).visibility!=='hidden'&&!el.matches(':disabled')).map(el=>({tag:el.tagName,cls:el.className,w:el.getBoundingClientRect().width,h:el.getBoundingClientRect().height})));const small=targets.filter(t=>t.w<43.9||t.h<43.9);if(small.length)console.log(JSON.stringify({release_touch:{route,width,scale,small}}));check(small.length===0,'all visible module actions fit touch '+route+' '+width+' '+scale);views++;
 }}finally{await page.evaluate(rows=>{for(const row of rows)row.el.style.fontSize=row.inline;},handle);await handle.dispose();await page.setViewportSize({width:390,height:1024});}
}
try{for(const locale of locales)for(const js of javascriptModes){profiles++;
 const context=await browser.newContext({locale:locale==='de'?'de-DE':'en-GB',javaScriptEnabled:js,viewport:{width:390,height:1024},hasTouch:true});context.setDefaultNavigationTimeout(60000);
 await context.route('**/*',async route=>{if(new URL(route.request().url()).origin!==f.origin){external++;await route.abort();}else await route.continue();});
 const page=await context.newPage();activePage=page;page.on('pageerror',e=>errors.push(e.message));await page.goto(f.origin+'/own-test-enter?role='+(locale==='de'?'admin_de':'admin'));
 for(const route of routes){const response=await page.goto(base+'?'+route);check(response.status()===200,'actual module opens '+route);check(await page.locator('html').getAttribute('lang')===locale,'personal module language');check(await page.locator('[data-own-ui-translation]').count()===0,'custom interface text stays literal rather than becoming markup');if(locale==='en'){const untranslated=await page.locator('main h1,main h2,main h3,main button,main summary,main th,main legend,main option,main a,main label').evaluateAll((nodes,labels)=>nodes.map(n=>({tag:n.tagName,original:[...(n.matches('[data-original-content]')?[n]:[]),...n.querySelectorAll('[data-original-content]')].map(o=>o.textContent.replace(/\s+/g,' ').trim()),text:(n.tagName==='LABEL'?[...n.childNodes].filter(c=>c.nodeType===Node.TEXT_NODE).map(c=>c.textContent).join(''):n.textContent).replace(/\s+/g,' ').trim()})).filter(n=>!n.original.includes(n.text)&&Object.hasOwn(labels,n.text)),f.data.labels);if(untranslated.length)console.log(JSON.stringify({release_english_remaining:{route,js,untranslated}}));check(untranslated.length===0,'fixed English controls including dynamic editors '+route);const untranslatedAttributes=await page.locator('main [aria-label],main [placeholder],main [title]').evaluateAll((nodes,labels)=>nodes.flatMap(node=>['aria-label','placeholder','title'].map(attribute=>({attribute,text:(node.getAttribute(attribute)||'').replace(/\s+/g,' ').trim()}))).filter(row=>Object.hasOwn(labels,row.text)),f.data.labels);if(untranslatedAttributes.length)console.log(JSON.stringify({release_english_attributes:{route,js,untranslated:untranslatedAttributes}}));check(untranslatedAttributes.length===0,'accessible English labels and placeholders '+route);}
  if(locale==='en'&&['view=website&tab=pages','view=website&tab=events'].includes(route)){const expected=route.endsWith('pages')?'Pages <b data-own-ui-translation>literal</b> & entries':'Events <b data-own-ui-translation>literal</b> & archive';check((await page.locator('main').innerText()).includes(expected),'reviewed personal interface override remains visible as literal text');}
  await fit(page,route);console.log(JSON.stringify({release_view:{locale,js,route,views}}));}
 await page.goto(base+'?view=press');const form=page.locator('form').filter({has:page.locator('input[name=operation][value=communication-save]')});check(await form.count()===1,'real press editor available');
 const original='Titel Suchen <literal> & ä🙂';await form.locator('input[name=title]').fill(original);check(await form.locator('input[name=title]').inputValue()===original,'human text remains exact');await form.locator('input[name=title]').focus();await page.keyboard.press('Tab');check(await form.locator('input[name=summary]').evaluate(el=>el===document.activeElement),'keyboard focus reaches the next labelled field');
 if(js){
  const rich=form.locator('[data-kh-richtext]');check(await rich.count()>0,'actual rich text editor mounted');
  // A failed private navigation must preserve the current form and its original input.
  const link=page.locator('a[data-nav][href*="section=templates"]').first();check(await link.count()===1,'real private navigation exists');
  const menu=link.locator('xpath=ancestor::details[1]');
  if(await menu.count() && !await menu.evaluate(node=>node.open))await menu.locator(':scope > summary').tap();
  let attempted=false;
  await page.route('**/*section=templates*',r=>{attempted=true;return r.abort('failed');});
  await link.click();
  await page.getByRole('button',{name:locale==='en'?'Discard changes':'Änderungen verwerfen',exact:true}).click();
  await page.locator('[data-manager-navigation-error]').waitFor({state:'visible'});
  check(attempted && await form.locator('input[name=title]').inputValue()===original,'failed navigation retains unsaved source text');
  await page.unroute('**/*section=templates*');
  const editable=rich.locator('[contenteditable=true]').first();if(await editable.count()){await editable.fill('0 Original Text Suchen ä🙂');check((await editable.innerText()).includes('0 Original Text Suchen ä🙂'),'formatted human content stays literal');}
 }
 if(locale==='en'&&js){
  const originalUrl=page.url(),originalFields=await form.evaluate(node=>[...new FormData(node)].filter(([,value])=>typeof value==='string'));
  const submit=form.getByRole('button',{name:'Save draft',exact:true}).first();let blocked=0,committedStatus=0,deliveryError=null,releaseDelivery;
  const deliveryFinished=new Promise(resolve=>releaseDelivery=resolve);
  await page.route('**/vereinsverwaltung/**',async route=>{if(route.request().method()==='POST'&&route.request().postData()?.includes('communication-save')){blocked++;try{const accepted=await route.fetch({timeout:60000,maxRedirects:0});committedStatus=accepted.status();await accepted.dispose();await route.abort('failed');}catch(error){deliveryError=error.message;}finally{releaseDelivery();}}else await route.continue();});
  let deliveryDeadline;await submit.tap();try{await Promise.race([deliveryFinished,new Promise((_,reject)=>deliveryDeadline=setTimeout(()=>reject(new Error('Actual committed save did not finish.')),65000))]);}finally{clearTimeout(deliveryDeadline);}check(deliveryError===null,'actual committed response finishes before the transport is dropped');await form.locator('[data-save-status]').waitFor({state:'visible'});check(blocked===1&&committedStatus===200&&await form.locator('input[name=title]').inputValue()===original,'lost acknowledgement after actual committed save retains original form and retry key');check((await form.locator('[data-save-status]').innerText()).includes('Your input is retained'),'uncertain committed save has an English recovery message');await fit(page,'press-save-uncertain');await page.screenshot({path:f.root+'/release-interface-save-uncertain-en.png',fullPage:false});await page.unroute('**/vereinsverwaltung/**');
  await submit.tap();await page.waitForFunction(()=>[...document.forms].find(f=>f.elements.namedItem('operation')?.value==='communication-save')?.elements.namedItem('id')?.value);savedDrafts++;
  check(await form.locator('input[name=title]').inputValue()===original,'real save after failure preserves original human title');check(await form.locator('input[name=version]').inputValue()==='1','retry creates exactly one initial revision');
  const replay=await context.request.post(originalUrl,{form:Object.fromEntries(originalFields),maxRedirects:0});check(replay.status()===303,'original saved request can be recovered idempotently');
  await page.reload();check(await form.locator('input[name=version]').inputValue()==='1'&&await form.locator('input[name=title]').inputValue()===original,'recovered request preserves the first complete saved original');
 }
 await page.screenshot({path:f.root+'/release-interface-'+locale+'-'+(js?'js':'nojs')+'.png',fullPage:true});await context.close();
}
check(external===0&&errors.length===0,'no external actions or browser errors');const result={checks,views,profiles,saved_drafts:savedDrafts,external_actions:external,browser_errors:errors};await writeFile(f.root+'/release-interface-results.json',JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({release_interface_browser:result}));
}catch(error){if(activePage&&!activePage.isClosed()){await activePage.screenshot({path:f.root+'/release-interface-failure.png'}).catch(()=>{});await activePage.content().then(html=>writeFile(f.root+'/release-interface-failure.html',html)).catch(()=>{});}throw error;}finally{await browser.close();}
