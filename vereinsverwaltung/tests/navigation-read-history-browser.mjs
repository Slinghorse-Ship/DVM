import fs from'node:fs';import{createHash}from'node:crypto';
const f=JSON.parse(fs.readFileSync(process.argv[2],'utf8')),data=f.data;
const{chromium}=await import(process.env.PLAYWRIGHT_MODULE);const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,profiles=0,businessPosts=0,external=0,clients=0,active=null;const errors=[],assets=[],unexpectedDialogs=[],roles=[],cache=new Map();
const check=(value,label)=>{if(!value)throw Error(label);checks++;console.log('PASS '+label);};
const route=(origin,extra={})=>origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'finance',tab:'export',...data.period,...extra});
// The account page now posts the personal language setting through the
// manager. Only accept that exact form once, before the read-only checks.
const languageSetup=new WeakMap();
function personalLanguage(context,url,request){
 const locale=languageSetup.get(context);
 if(!locale||url.searchParams.get('view')!=='settings'||url.searchParams.get('tab')!=='account'
  ||url.searchParams.get('account_native')!=='1'||[...url.searchParams].length!==3)return false;
 const fields=new URLSearchParams(request.postData()||'');
 if(fields.get('action')!=='account-native'||fields.get('operation')!=='select-language'
  ||fields.get('interface_locale')!==locale||!fields.get('csrf')||[...fields].length!==4)return false;
 languageSetup.delete(context);
 return true;
}
async function context(origin,js,width){const c=await browser.newContext({viewport:{width,height:1000},hasTouch:true,javaScriptEnabled:js,serviceWorkers:'block',extraHTTPHeaders:{'X-Owned-Outgoing-Invoice-Client':String(++clients)}});c.on('page',p=>{active=p;p.setDefaultNavigationTimeout(60000);p.on('pageerror',e=>errors.push(e.message));p.on('dialog',async d=>{unexpectedDialogs.push(d.type());await d.dismiss();});});await c.route('**/*',async r=>{const u=new URL(r.request().url());if(u.origin!==origin){external++;return r.abort();}if(r.request().method()==='POST'&&u.pathname==='/vereinsverwaltung/'){if(personalLanguage(c,u,r.request()))return r.continue();businessPosts++;return r.abort();}if(r.request().method()==='GET'&&/\.(?:css|js|mjs|svg|png|woff2?)$/.test(u.pathname)){let saved=cache.get(u.href);if(!saved){const response=await r.fetch();if(!response.ok()){assets.push({url:u.href,status:response.status()});return r.abort();}const headers=response.headers();delete headers['set-cookie'];saved={status:response.status(),headers,body:await response.body()};cache.set(u.href,saved);}return r.fulfill(saved);}return r.continue();});return c;}
async function go(p,url,js){const r=await p.goto(url,{waitUntil:'load'});check(r.status()<500,'actual manager GET has no server failure '+r.status());if(js)await p.waitForFunction(()=>!!window.KulturhusNavigation);return r;}
async function login(p,origin,role,locale,js){await go(p,origin+'/login',false);await p.locator('[name=email]').fill(f.accounts[role].email);await p.locator('[name=password]').fill(f.password);await Promise.all([p.waitForURL(u=>u.pathname==='/vereinsverwaltung/'),p.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).click()]);await go(p,origin+'/account?section=language',false);const form=p.locator('form:has([name=operation][value=select-language])');await form.locator('[name=interface_locale]').selectOption(locale);languageSetup.set(p.context(),locale);
 try{
  await Promise.all([p.waitForNavigation(),form.getByRole('button').click()]);
  check(await form.locator('[name=interface_locale]').inputValue()===locale,'account language applied');
 }finally{languageSetup.delete(p.context());}
}
async function bankLink(p,js){const toggle=p.locator('button[data-menu]'),plain=p.locator('a.mobile-menu-no-script');if(js){if(await toggle.isVisible()&&await toggle.getAttribute('aria-expanded')==='false')await toggle.click();}else if(await plain.isVisible())await plain.click();const link=p.locator('#navigation .nav-group a[href*="view=finance"][href*="tab=bank"]').first();if(!await link.isVisible())await link.locator('xpath=ancestor::details[1]').locator('summary').click();check(await link.isVisible(),'actual primary bank menu destination is available');return link;}
async function bankReady(p){await p.locator('[data-bank-workspace]').waitFor({state:'visible'});await p.waitForURL(u=>u.searchParams.get('view')==='finance'&&u.searchParams.get('tab')==='bank');}
async function exportReady(p,url){
 await p.waitForURL(url);
 const params=new URL(url).searchParams;
 if(params.get('check_export')==='1'&&params.get('from')===data.period.from){
  // A checked period is displayed as a summary. Verify the actual download
  // fields and the link for changing the selection, without submitting it.
  await p.locator('[data-export-selection-summary]').waitFor({state:'visible'});
  const edit=new URL(await p.locator('[data-export-change]').getAttribute('href'),url);
  for(const field of ['from','to']){
   const stored=await p.locator('[data-export-downloads] [name='+field+']').inputValue();
   check(edit.searchParams.get(field)===data.period[field]&&stored===data.period[field],
    'checked export keeps its original '+field+' date in both actions');
  }
 }else{
  await p.locator('[data-export-period]').waitFor({state:'visible'});
  check(await p.locator('[data-export-period] [name=to]').inputValue()===data.period.to,'actual return retains the whole original end date');
 }
}
async function closeMenu(p,js){if(js&&await p.locator('button[data-menu]').getAttribute('aria-expanded')==='true')await p.locator('[data-menu-close]').click();}
const variants=[];for(const app of['front','direct'])for(const locale of['de','en'])variants.push({app,locale,js:true});variants.push({app:'front',locale:'de',js:false},{app:'direct',locale:'en',js:false});
try{
for(const profile of variants){const origin=f.origins[profile.app],tag=profile.app+'/'+(profile.js?'js':'nojs')+'/'+profile.locale;console.log('ACTUAL READ HISTORY PROFILE '+tag);
 for(const role of(profile.js?['reader','admin']:['reader'])){const label=tag+'/'+role,c=await context(origin,profile.js,role==='reader'?390:1440),p=await c.newPage();await login(p,origin,role,profile.locale,profile.js);await go(p,route(origin,{check_export:'1'}),profile.js);check(await p.locator('[data-export-check]').count()===2,'actual source contains precisely its own original invoice issues '+label);const ownLinks=await p.locator('[data-export-check] a').evaluateAll(nodes=>nodes.map(n=>new URL(n.href).searchParams.get('entry')));check(ownLinks.length===2&&ownLinks.every(id=>id===data.entry),'actual complete source correction identities belong only to the original own invoice '+label);check((await p.locator('[data-finance-export]').innerText()).includes(profile.locale==='en'?'1. Select the period':'1. Zeitraum auswählen'),'actual original locale is retained '+label);
  if(profile.js){const contracts=await p.evaluate(origin=>{const blocked=['file','download','export','print','preview','asset','updates','poll','json','ajax'].map(key=>window.KulturhusNavigation.eligible(new URL(origin+'/vereinsverwaltung/?view=finance&tab=export&'+key+'=1')));return{blocked,bank:window.KulturhusNavigation.eligible(new URL(origin+'/vereinsverwaltung/?view=finance&tab=bank')),search:window.KulturhusNavigation.eligible(new URL(origin+'/vereinsverwaltung/?view=finance&tab=receipts&q=0%20export')),cross:window.KulturhusNavigation.eligible(new URL('https://example.invalid/vereinsverwaltung/?view=finance')),path:window.KulturhusNavigation.eligible(new URL(origin+'/account/')),callback:window.KulturhusNavigation.eligible(new URL(origin+'/vereinsverwaltung/?state=original&code=original')),handbook:window.KulturhusNavigation.eligible(new URL(origin+'/vereinsverwaltung/?view=handbook'))};},origin);for(const [i,value]of contracts.blocked.entries())check(value===false,'actual reserved endpoint class remains ineligible '+i+' '+label);check(contracts.bank&&contracts.search&&!contracts.cross&&!contracts.path&&!contracts.callback&&!contracts.handbook,'actual same-origin read eligibility retains all original endpoint boundaries '+label);await p.evaluate(()=>{window.historyDocumentMarker='original reserved document';});}
  let link=await bankLink(p,profile.js),source=p.url();await link.click();await bankReady(p);if(profile.js)check(await p.evaluate(()=>window.historyDocumentMarker===undefined),'actual departure from reserved HTML uses a full native document '+label);await p.goBack();await exportReady(p,source);check(await p.locator('[data-export-check]').count()===2&&await p.locator('[data-export-selection-summary]').isVisible(),'actual browser back restores exactly the original invoice scope '+label);await p.goForward();await bankReady(p);check(new URL(p.url()).searchParams.get('tab')==='bank','actual forward restores the intended bank destination '+label);
  if(profile.js){
   await go(p,route(origin),true);await p.evaluate(()=>{window.historyDocumentMarker='eligible original document';});link=await bankLink(p,true);source=p.url();await link.click();await bankReady(p);check(await p.evaluate(()=>window.historyDocumentMarker==='eligible original document'),'actual ordinary eligible navigation keeps its existing document '+label);await p.goBack();await exportReady(p,source);check(await p.evaluate(()=>window.historyDocumentMarker==='eligible original document'),'actual ordinary back retains the existing dynamic history contract '+label);await closeMenu(p,true);
   await go(p,route(origin,{check_export:'1'}),true);const advisor=p.locator('#datev-form [name=advisor]'),raw='0 Original edit <&> ä🙂';await advisor.fill(raw);link=await bankLink(p,true);source=p.url();await link.click();let dialog=p.getByRole('dialog');await dialog.waitFor({state:'visible'});await dialog.getByRole('button',{name:/^(Abbrechen|Cancel)$/,exact:true}).click();check(p.url()===source&&await advisor.inputValue()===raw,'actual canceled native departure keeps the whole original local edit and URL '+label);await link.click();dialog=p.getByRole('dialog');await dialog.waitFor({state:'visible'});await dialog.getByRole('button',{name:/^(Änderungen verwerfen|Discard changes)$/,exact:true}).click();await bankReady(p);check(await p.locator('#datev-form').count()===0,'actual consciously confirmed native departure reaches its destination '+label);
   const invalid=await go(p,route(origin,{check_export:'1',from:'0'}),true);check(invalid.status()===422,'actual invalid original date has its current validation status '+label);link=await bankLink(p,true);source=p.url();await link.click();await bankReady(p);await p.goBack();await exportReady(p,source);check(await p.locator('[data-export-period] [name=from]').inputValue()==='0'&&await p.locator('[data-export-check],[data-export-downloads],[data-datev-preview]').count()===0,'actual native return retains the whole invalid date without substitute results '+label);await closeMenu(p,true);
   await go(p,route(origin,{check_export:'1'}),true);const length=await p.evaluate(()=>history.length);await p.evaluate(url=>{void window.KulturhusNavigation.navigate(url,{replace:true});},origin+'/vereinsverwaltung/?view=finance&tab=bank');await bankReady(p);check(await p.evaluate(()=>history.length)===length,'actual explicit native replace retains the original history length '+label);
  }
  roles.push({profile:tag,role,complete:true});await c.unrouteAll({behavior:'wait'});await c.close();
 }profiles++;
}
check(external===0&&businessPosts===0,'actual navigation makes no external requests or financial POSTs');check(errors.length===0,'actual navigation has no JavaScript failures '+JSON.stringify(errors));check(assets.length===0,'actual navigation has no failed required assets '+JSON.stringify(assets));check(unexpectedDialogs.length===0,'actual native departure has no duplicate browser discard prompt');const result={suite:'navigation-read-history-browser',checks,complete_profiles:profiles,roles,business_posts:businessPosts,external_requests:external,javascript_errors:errors.length,asset_failures:assets.length,unexpected_native_dialogs:unexpectedDialogs.length};fs.writeFileSync(f.root+'/navigation-read-history-results.json',JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify(result));
}catch(error){if(active&&!active.isClosed()){const failure={error:String(error),url:active.url(),body:await active.locator('body').innerText().catch(()=>''),html:await active.content()};fs.writeFileSync(f.root+'/navigation-read-history-failure.json',JSON.stringify(failure,null,2)+'\n');console.error(JSON.stringify({error:String(error),url:failure.url,body:failure.body.slice(-2500)}));}throw error;}finally{await browser.close();}
