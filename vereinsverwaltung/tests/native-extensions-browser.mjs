import {readFile,writeFile,mkdir} from 'node:fs/promises';
import assert from 'node:assert/strict';
const f=JSON.parse(await readFile(process.env.DVM_EDITORIAL_WORKFLOW_FIXTURE,'utf8'));
if(!/^http:\/\/127\.0\.0\.1:[0-9]+$/.test(f.origin))throw new Error('Own loopback extension fixture required.');
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||'/usr/bin/chromium',args:['--no-sandbox']});
const endpoint=f.origin+'/vereinsverwaltung/?view=settings&tab=extensions';const errors=[];let checks=0,external=0,states=0,posts=0;
const artifacts=process.env.DVM_EXTENSIONS_ARTIFACTS||f.root;await mkdir(artifacts,{recursive:true});
function check(value,label){assert.ok(value,label);checks++;}
async function context(js=true,size={width:390,height:844},role='admin'){
 const c=await browser.newContext({javaScriptEnabled:js,viewport:size});await c.route('**/*',route=>{if(new URL(route.request().url()).origin!==f.origin){external++;return route.abort();}return route.continue();});
 c.setDefaultNavigationTimeout(120000);
 c.on('page',page=>{page.on('pageerror',error=>errors.push(error.message));page.on('request',request=>{if(request.method()==='POST')posts++;});});
 check((await c.request.get(f.origin+'/own-test-enter?role='+role,{maxRedirects:0})).status()===303,'actual native fixture session '+role);return c;
}
async function action(page,name){await page.locator('#extension-website-notice form').filter({has:page.locator('input[name="action"][value="extension-'+name+'"]')}).getByRole('button').click();await page.locator('.native-extensions').waitFor();}
try{
 const c=await context(),page=await c.newPage();await page.goto(f.origin+'/vereinsverwaltung/?view=dashboard',{waitUntil:'networkidle'});await page.evaluate(()=>window.ownExtensionDocument='retained');
 await page.evaluate(url=>window.KulturhusNavigation.navigate(url),endpoint);await page.locator('.native-extensions').waitFor();
 check(await page.evaluate(()=>window.ownExtensionDocument)==='retained','actual SPA navigation loads registered extension assets without replacing the document');
 check(!await page.locator('[data-manager-navigation-error]').count(),'extension navigation has no unregistered asset failure');
 await action(page,'install');await page.locator('.extension-configuration summary').click();
 await page.getByLabel('Hinweis',{exact:true}).fill('Actual <script>escaped</script> $1 notice');await page.getByLabel('Lokale Zieladresse (optional)',{exact:true}).fill('/own-extension-page');await page.getByLabel('Ergänzung im Seitentitel (optional)',{exact:true}).fill('Extension proof');await page.getByRole('button',{name:'Speichern',exact:true}).click();await page.locator('.native-extensions').waitFor();await action(page,'enable');
 const publicContext=await browser.newContext();await publicContext.route('**/*',route=>{if(new URL(route.request().url()).origin!==f.origin){external++;return route.abort();}return route.continue();});const pub=await publicContext.newPage();const published=await pub.goto(f.origin+'/own-extension-page',{waitUntil:'networkidle'});if(published.status()!==200)console.error('Own public extension response',published.status(),(await pub.locator('body').innerText()).slice(0,500));check(published.status()===200,'actual original public content remains available');
 check((await pub.title()).includes('Extension proof'),'actual public title passes through the property contract');
 check((await pub.getByRole('complementary',{name:'Hinweis',exact:true}).innerText())==='Actual <script>escaped</script> $1 notice','actual final HTML response renders escaped notice and literal replacement markers');
 check(!await pub.locator('script').filter({hasText:'escaped'}).count(),'notice text never creates executable script');
 const publicTarget=await pub.getByRole('complementary',{name:'Hinweis',exact:true}).getByRole('link').boundingBox();check(publicTarget.height>=43&&publicTarget.width>=43,'actual public notice link remains a touch target');
 const originalSize=pub.viewportSize();
 await pub.setViewportSize({width:320,height:640});
 const mobileLink=pub.getByRole('complementary',{name:'Hinweis',exact:true}).getByRole('link');
 const mobileBox=await mobileLink.boundingBox();
 check(mobileBox.height>=44&&mobileBox.width>=44&&mobileBox.x>=0&&mobileBox.x+mobileBox.width<=320&&await mobileLink.evaluate(el=>el.scrollWidth<=el.clientWidth),'public notice wraps inside the phone viewport and remains a touch target');
 await pub.setViewportSize(originalSize);
 const url=f.origin+'/extensions/website-notice';const urlResponse=await publicContext.request.get(url);check(urlResponse.status()===200&&(await urlResponse.json()).path==='/own-extension-page','actual namespaced URL contract exposes only configured public notice');
 check((await publicContext.request.head(url)).status()===200&&(await publicContext.request.post(url,{form:{text:'write'}})).status()===405,'actual extension URL preserves HEAD and refuses POST');
 await page.screenshot({path:artifacts+'/extensions-phone.png',fullPage:true});
 const read=await c.request.get(endpoint+'&extensions_json=1');check(read.status()===200,'actual authenticated extension read endpoint');const row=(await read.json()).extensions.find(row=>row.id==='website-notice');const csrf=await page.locator('input[name="csrf"]').first().inputValue();
 const badCsrf=await c.request.post(endpoint,{headers:{Accept:'application/json'},form:{action:'extension-disable',plugin:'website-notice',revision:String(row.revision),csrf:'wrong'}});check(badCsrf.status()===403,'actual lifecycle POST rejects invalid CSRF');
 const stale=await c.request.post(endpoint,{headers:{Accept:'application/json'},form:{action:'extension-disable',plugin:'website-notice',revision:'0',csrf}});check(stale.status()===409,'actual stale lifecycle POST reports conflict and cannot overwrite current state');
 check((await publicContext.request.get(url)).status()===200,'failed protected writes preserve original public activation');
 for(const role of ['member','editor']){const rc=await context(true,{width:390,height:844},role);check((await rc.request.get(endpoint+'&extensions_json=1')).status()===403,'actual '+role+' cannot read extension configuration');check((await rc.request.post(endpoint,{headers:{Accept:'application/json'},form:{action:'extension-disable',plugin:'website-notice',revision:String(row.revision),csrf}})).status()===403,'actual '+role+' cannot alter plugin activation');await rc.close();}
 const anonymous=await browser.newContext();check((await anonymous.request.get(endpoint+'&extensions_json=1',{maxRedirects:0})).status()===303,'anonymous visitor cannot open plugin administration');await anonymous.close();
 for(const js of [true,false])for(const [width,height] of [[320,720],[390,844],[820,1180],[1440,1000],[844,390],[1180,820]])for(const font of [16,32]){
  const lc=await context(js,{width,height}),lp=await lc.newPage();check((await lp.goto(endpoint,{waitUntil:'domcontentloaded'})).status()===200,'actual protected extension view');await lp.locator('.native-extensions').waitFor();await lp.evaluate(()=>document.fonts.ready);await lp.evaluate(font=>document.documentElement.style.fontSize=font+'px',font);
  const layout=await lp.evaluate(()=>{const panel=document.querySelector('.native-extensions');return {fits:document.documentElement.scrollWidth<=innerWidth+1,count:panel.querySelectorAll('.extension-card').length,closed:[...panel.querySelectorAll('details')].every(item=>!item.open),targets:[...panel.querySelectorAll('button,a,summary')].filter(item=>item.getClientRects().length).map(item=>({width:item.getBoundingClientRect().width,height:item.getBoundingClientRect().height,label:item.textContent})),error:/Fatal error:|SQLSTATE\[|Stack trace:/.test(document.body.innerText)};});
  if(!layout.fits)await lp.screenshot({path:artifacts+'/extensions-overflow.png',fullPage:true});check(layout.fits,'extension page fits '+[js,width,height,font]);check(layout.count<=9&&layout.closed,'catalog stays bounded and setup stays collapsed');check(!layout.error,'extension page contains no runtime exception');for(const target of layout.targets)check(target.width>=43&&target.height>=43,'actual touch target '+target.label);
  await lp.locator('.extension-configuration summary').click();check(await lp.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'expanded configuration fits doubled font/landscape');states++;await lc.close();if(states%12===0)console.log('PASS '+states+' actual extension layouts so far');
 }
 const nj=await context(false),plain=await nj.newPage();await plain.goto(endpoint);await plain.locator('.extension-configuration summary').click();await plain.getByLabel('Hinweis',{exact:true}).fill('Actual no-JavaScript notice');await plain.getByRole('button',{name:'Speichern',exact:true}).click();await plain.locator('.native-extensions').waitFor();check((await (await publicContext.request.get(url)).json()).text==='Actual no-JavaScript notice','actual form saves and publishes configuration with JavaScript disabled');await nj.close();
 await page.goto(endpoint);await action(page,'disable');check((await publicContext.request.get(url)).status()===404,'deactivation immediately withdraws actual public URL');await pub.reload();check(!await pub.getByRole('complementary',{name:'Hinweis',exact:true}).count()&&!(await pub.title()).includes('Extension proof'),'deactivation immediately restores original title and HTML');
 const state=(await (await c.request.get(endpoint+'&extensions_json=1')).json()).extensions.find(row=>row.id==='website-notice');const rejectUninstall=await c.request.post(endpoint,{headers:{Accept:'application/json'},form:{action:'extension-uninstall',plugin:'website-notice',revision:String(state.revision),csrf}});check(rejectUninstall.status()===422,'actual uninstall requires explicit removal confirmation');
 await page.locator('.extension-remove summary').click();await page.getByLabel('Einstellungen dieser Erweiterung löschen',{exact:true}).check();await action(page,'uninstall');check(await page.locator('#extension-website-notice').getByRole('button',{name:'Installieren',exact:true}).count()===1,'actual confirmed uninstall returns to uninstalled state');
 check(errors.length===0,'no actual browser JavaScript errors');check(external===0,'no external browser or provider requests');
 const result={suite:'native-extensions-browser',states,checks,protected_http_posts:posts,external_requests:external,javascript_errors:errors,live_transport:false};await writeFile(f.data.result_file,JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify(result));await publicContext.close();await c.close();
}finally{await browser.close();}
