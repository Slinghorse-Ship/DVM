import {readFile,writeFile,mkdir} from 'node:fs/promises';
import assert from 'node:assert/strict';
const f=JSON.parse(await readFile(process.env.DVM_EDITORIAL_WORKFLOW_FIXTURE,'utf8'));
const origins=[f.origin,f.data.native_origin];for(const origin of origins)assert.match(origin,/^http:\/\/127\.0\.0\.1:[0-9]+$/);
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||'/usr/bin/chromium',args:['--no-sandbox']});
let checks=0,states=0,external=0,posts=0;const errors=[],assets=new Map(),artifacts=process.env.DVM_ROUTING_ARTIFACTS||'/tmp/kulturhus-routing-browser-proof';await mkdir(artifacts,{recursive:true});
const check=(ok,label)=>{assert.ok(ok,label);checks++;};
const endpoint=f.origin+'/vereinsverwaltung/?view=website&tab=technical';
async function context(js=true,viewport={width:390,height:844}){const c=await browser.newContext({javaScriptEnabled:js,viewport});c.setDefaultNavigationTimeout(60000);await c.route('**/*',async route=>{const u=new URL(route.request().url());if(!origins.includes(u.origin)){external++;return route.abort();}if(route.request().method()==='POST')posts++;
 if(route.request().method()==='GET'&&/^\/(?:vereinsverwaltung\/[^/]+|assets\/[^/]+)\.(?:css|js|mjs|svg|woff2?)$/.test(u.pathname)){
  if(!assets.has(u.href))assets.set(u.href,(async()=>{const r=await route.fetch();const headers=r.headers();delete headers['content-length'];delete headers['content-encoding'];delete headers['set-cookie'];return{status:r.status(),headers,body:await r.body()};})());return route.fulfill(await assets.get(u.href));}return route.continue();});c.on('page',p=>p.on('pageerror',e=>errors.push(e.message)));await c.request.get(f.origin+'/own-test-enter');await c.request.get(f.data.native_origin+'/own-test-enter');return c;}
function templateForm(page){return page.locator('form[data-model-form]').filter({has:page.locator('input[name="key"][value="routing_browser"]')});}
async function saveSlash(page,form,slash){
 const before=Number(await form.locator('input[name="version"]').inputValue());await form.locator('select[name="url_slash"]').selectOption(slash);
 const posted=page.waitForResponse(response=>response.request().method()==='POST'&&new URL(response.url()).origin===new URL(page.url()).origin);
 await form.getByRole('button',{name:'Vorlagenänderung speichern',exact:true}).click();const response=await posted;check([200,303].includes(response.status()),'actual template save response succeeds');
 // A document POST may still be redirecting when its response is observed.
 await templateForm(page).locator('input[name="version"][value="'+(before+1)+'"]').waitFor({state:'attached'});
 check(await templateForm(page).locator('input[name="version"]').inputValue()===String(before+1),'the selected template advances by exactly one version');
 check(await templateForm(page).locator('select[name="url_slash"]').inputValue()===slash,'fresh server form confirms stored slash rule');
}
async function openTemplate(page,editor){
 check((await page.goto(editor)).status()===200,'actual model catalogue opens');
 const catalogue=page.locator('.model-catalogue');
 await catalogue.getByRole('link',{name:'Vorlagen',exact:true}).click();
 const search=catalogue.locator('.model-catalogue-search');
 await search.locator('input[name=model_kind][value=template]').waitFor({state:'attached'});
 await search.locator('[name=model_q]').fill(f.data.template);
 await search.getByRole('button',{name:'Suchen',exact:true}).click();
 await page.waitForURL(u=>u.searchParams.get('model_q')===f.data.template);
 const item=catalogue.locator('a.model-catalogue-item').filter({hasText:'Eigene Adressregeln'});
 await item.click();
 const form=templateForm(page);
 await form.waitFor();
 check(await form.count()===1&&await form.locator('[name=operation]').inputValue()==='model-template','only the selected routing template opens for editing');
 return form;
}
async function openRules(form){const rules=form.locator('.template-url-settings');if(!await rules.evaluate(node=>node.open))await rules.locator(':scope > summary').click();}
try{
 if(process.env.DVM_ROUTING_MATRIX_ONLY!=='1')for(const js of [true,false]){
  const c=await context(js),page=await c.newPage();for(const editEndpoint of [endpoint,f.data.native_origin+'/?view=model']){const native=editEndpoint!==endpoint;let form=await openTemplate(page,editEndpoint);await openRules(form);await saveSlash(page,form,'always');
  const test=await c.request.get((native?f.data.native_origin:f.origin)+(native?'/site':'')+'/routing/category',{maxRedirects:0});check(test.status()===308&&test.headers().location===(native?'/site':'')+'/routing/category/','saved current template immediately changes actual public slash redirect');
  form=templateForm(page);await openRules(form);await saveSlash(page,form,'never');
  const payload=await templateForm(page).evaluate(node=>Object.fromEntries(new FormData(node)));
  for(const [change,label]of[[{csrf:'wrong'},'wrong CSRF'],[{version:String(Number(payload.version)-1)},'stale template version'],[{url_page_marker:'../'},'invalid finite route rule']]){const rejected=await c.request.post(editEndpoint,{form:{...payload,...change},maxRedirects:0});posts++;check(rejected.status()>=400&&rejected.status()<500,'actual protected model endpoint rejects '+label+' js='+js+' native='+native+' status='+rejected.status());const message=await rejected.text();if(label==='stale template version')check(/inzwischen|version/i.test(message),'stale actual request reports version conflict');if(label==='invalid finite route rule')check(/Seitenwechsel|Pfad|Adress/i.test(message),'invalid actual request reports finite URL rule');}
  await page.reload();check(await templateForm(page).locator('input[name="url_page_marker"]').inputValue()==='page'&&await templateForm(page).locator('input[name="version"]').inputValue()===payload.version,'rejected template posts preserve exact current route rules and version');
  }
  for(const origin of origins){const prefix=origin===f.origin?'':'/site';
   await page.goto(origin+prefix+'/aktuelles/category/page/2');check(await page.locator('article.news-card').count()===1,'actual news second path page contains one original');check((await page.locator('main').getAttribute('data-url-context')).includes('category'),'actual markup carries finite parameter context');check(new URL(await page.locator('link[rel="canonical"]').getAttribute('href')).pathname===prefix+'/aktuelles/category/page/2','actual canonical preserves suffix and pager');
   await page.getByRole('link',{name:'← Neuere Beiträge',exact:true}).click();check(await page.locator('article.news-card').count()===12,'actual configured news pager reaches first twelve originals');check(new URL(page.url()).pathname===prefix+'/aktuelles/category','actual news pager keeps configured category and first-page canonical');
   await page.goto(origin+prefix+'/veranstaltungen/2050/seite/2/');check(await page.locator('article.event-row').count()===1,'real programme applies path year and pager');check(!(await page.locator('body').innerText()).includes('ANDERES-JAHR'),'year segment genuinely filters unrelated year');await page.getByRole('navigation',{name:'Weitere Veranstaltungen'}).getByRole('link',{name:'Seite 1',exact:true}).click();await page.waitForURL(u=>u.pathname===prefix+'/veranstaltungen/2050/',{waitUntil:'domcontentloaded'});await page.locator('article.event-row').nth(19).waitFor({state:'attached'});check(await page.locator('article.event-row').count()===20,'real programme pager reaches twenty originals');check(new URL(page.url()).pathname===prefix+'/veranstaltungen/2050/','programme pager retains year and slash policy');
   await page.goto(origin+prefix+'/galerie/category/page/2');check(await page.locator('.public-album').count()===1,'actual gallery second page uses the same configured path contract');const galleryForm=page.locator('form[data-public-gallery-page]').first();await galleryForm.locator('select[name="page"]').selectOption('1');await galleryForm.getByRole('button',{name:'Anzeigen'}).click();check(await page.locator('.public-album').count()===6,'actual gallery GET form works with JS='+js);check(new URL(page.url()).pathname===prefix+'/galerie/category','gallery form retains parameters and canonicalizes query pager');
   await page.goto(origin+prefix+'/en/stories/category/page/2');check(await page.locator('article.news-card').count()===1&&await page.locator('html').getAttribute('lang')==='en','actual translated basis uses real path pagination');check(new URL(await page.locator('link[rel="canonical"]').getAttribute('href')).pathname===prefix+'/en/stories/category/page/2','translated canonical preserves declared suffix');
   for(const [path,status] of [['/routing/private',404],['/routing/exact',200],['/routing/exact/more',404],['/fr/routing/category',404],['/routing?page[]=2',400],['/routing/category/page/0',404]]){const response=await c.request.get(origin+prefix+path,{maxRedirects:0});check(response.status()===status,'actual router original precedence '+prefix+path);check(!(await response.text()).includes('GEHEIMES-ORIGINAL'),'actual error does not expose private original');}
   for(const [path,canonical]of[['/veranstaltungen/2050/seite/99/','/veranstaltungen/2050/seite/2/'],['/galerie/category/page/99','/galerie/category/page/2']]){await page.goto(origin+prefix+path);check(JSON.parse(await page.locator('main').getAttribute('data-url-context')).page===2&&new URL(await page.locator('link[rel="canonical"]').getAttribute('href')).pathname===prefix+canonical,'actual clamped final page matches routing context and canonical '+path);}
   const maximum=await c.request.get(origin+prefix+f.data.long_path);check(maximum.status()===200,'real router keeps 180-byte original bound separate from long transient suffix');
   const query=await c.request.get(origin+prefix+'/routing?page=2',{maxRedirects:0});check(query.status()===200,'collision-safe query service remains usable without redirect loop');const exact=await c.request.get(origin+prefix+'/routing/page/2');check((await exact.text()).includes('Eigenes Pagerkind'),'exact pager child retains original content');const head=await c.request.head(origin+prefix+'/aktuelles/category/page/2');check(head.status()===200&&(await head.body()).length===0,'HEAD returns no rendered body');
   console.log('PASS routing actual router '+origin+' js='+js);
  }await c.close();
 }
 if(process.env.DVM_ROUTING_ACTIONS_ONLY!=='1')for(const js of [true,false])for(const [width,height]of[[320,720],[390,844],[768,1024],[1280,800]])for(const font of [16,32]){
  const c=await context(js,{width,height}),page=await c.newPage();
  for(const view of ['rules','segment','native-rules','native-segment','news','programme','native-news','native-programme']){const native=view.startsWith('native-'),mode=view.replace('native-','');if(mode==='rules'||mode==='segment'){const form=await openTemplate(page,native?f.data.native_origin+'/?view=model':endpoint);await openRules(form);if(mode==='segment')await form.locator('.template-url-settings > details').first().locator(':scope > summary').click();}else await page.goto((native?f.data.native_origin+'/site':f.origin)+(mode==='news'?'/aktuelles/category/page/2':'/veranstaltungen/2050/seite/2/'));
   await page.evaluate(size=>document.documentElement.style.fontSize=size+'px',font);const layout=await page.evaluate(()=>({fits:document.documentElement.scrollWidth<=innerWidth+1,targets:[...document.querySelectorAll('.template-url-settings summary,.template-url-settings label.check,.template-url-settings select,.template-url-settings input:not([type=hidden]):not([type=checkbox]),.template-url-settings textarea,.news-pagination a,.program-filters a')].filter(n=>n.getBoundingClientRect().width>0).map(n=>({h:n.getBoundingClientRect().height,w:n.getBoundingClientRect().width,label:n.textContent.slice(0,40)}))}));if(!layout.fits)await page.screenshot({path:artifacts+'/overflow-'+view+'-'+width+'-'+font+'-'+js+'.png',fullPage:true});check(layout.fits,'real '+view+' fits '+[width,font,js]);for(const target of layout.targets)check(target.h>=43&&target.w>=43,'real touch target '+target.label);states++;
  }await c.close();console.log('PASS routing responsive states '+states);
 }
 check(external===0,'no external requests');check(errors.length===0,'no browser JavaScript errors');const result={suite:'native-routing-browser',checks,states,posts,external_requests:external,javascript_errors:errors,live_transport:false};await writeFile(artifacts+'/result.json',JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify(result));
}finally{await browser.close();}
