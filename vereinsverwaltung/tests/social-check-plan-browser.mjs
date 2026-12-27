import fs from 'node:fs';
import {randomBytes} from 'node:crypto';
const f=JSON.parse(fs.readFileSync(0,'utf8'));
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,profiles=0,posts=0,external=0,viewports=0;const errors=[];
const check=(ok,label)=>{if(!ok)throw new Error(label);checks++;};
const url=(app,extra={})=>f.origin+(app==='manager'?'/vereinsverwaltung/':'/')+'?'+new URLSearchParams({view:'social',section:'sync',...extra});
const fields=page=>page.locator('[data-check-plan-form]').evaluate(form=>Object.fromEntries(new FormData(form)));
const postResponse=page=>{const pending=page.waitForResponse(r=>r.request().method()==='POST');pending.catch(()=>{});return pending;};
// Poll the rendered panel across POST navigations, including browsers with scripts disabled.
const waitText=(page,text)=>page.locator('.social-check-editor').getByText(text,{exact:true}).first().waitFor({state:'visible'});
try{
 for(const app of ['root','manager'])for(const locale of ['de','en'])for(const js of [true,false]){
  profiles++;const dialogs=[];const profile=app+':'+locale+':'+(js?'js':'nojs');const t=(de,en)=>locale==='en'?en:de;console.log('Actual check-plan browser',profile);
  const c=await browser.newContext({viewport:{width:390,height:900},hasTouch:true,javaScriptEnabled:js});c.setDefaultTimeout(60000);c.setDefaultNavigationTimeout(60000);
  await c.route('**/*',r=>new URL(r.request().url()).origin===f.origin?r.continue():(external++,r.abort('blockedbyclient')));
  c.on('page',page=>{page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>{dialogs.push(d.type());return d.type()==='beforeunload'?d.accept():d.dismiss();});});c.on('request',r=>{if(r.method()==='POST')posts++;});
  const p=await c.newPage();
  await p.goto(f.origin+'/own-test-enter?app='+app+'&locale='+locale);
  await p.goto(url(app,{section:'inbox',thread:f.items.facebook.thread}));
  const composer=p.locator('.chat-composer form').filter({has:p.locator('textarea[name=reply_text]')});const unsent='Own unsent check-plan reply '+profile+' ä🙂 <b>';
  await composer.locator('[name=reply_text]').fill(unsent);const humanKey=await composer.locator('[name=human_key]').inputValue();
  await p.locator('.chat-options>summary').tap();const link=p.locator('.chat-options a[href*="section=sync"]');
  check(await link.getAttribute('target')==='_blank','schedule settings have their own actual manager window');
  const popupPromise=p.waitForEvent('popup');await link.tap();const plan=await popupPromise;await plan.waitForLoadState('load');
  check(await composer.locator('[name=reply_text]').inputValue()===unsent&&await composer.locator('[name=human_key]').inputValue()===humanKey,'opening the actual schedule editor preserves the unsent literal human reply and its intention');
  check(await plan.locator('.social-check-editor h2').textContent()===t('Automatische Abrufzeiten','Automatic sync times'),'actual sync heading follows the personal language');
  if(app==='manager'){
   const beforeHelp=await fields(plan);const help=plan.locator(js?'dialog[data-manager-panel="help"]':'[data-nojs-help]');
   const summary=help.locator(':scope>summary');
   await (js?plan.locator('[data-task-help-entry]'):summary).tap();
   await help.locator('[data-task-help-article]').waitFor();
   check(await help.locator('[data-task-help-article]').getAttribute('data-task-help-article')==='social-conversations'&&(await help.locator('[data-task-help-article]').textContent()).includes(t('Optionen → Abrufzeiten','Options → Sync schedule'))&&(await help.locator('[data-task-help-article]').textContent()).includes(t('Zeiten speichern','Save schedule')),'actual schedule context reaches the current conversation help in the personal language');
   check(JSON.stringify(await fields(plan))===JSON.stringify(beforeHelp),'opening actual schedule help retains every original form value and key');await (js?help.locator('header button').first():summary).tap();
   if(js)await help.waitFor({state:'detached'});
  }
  for(const channel of ['meta','stadtlandfunk']){
   const channelNavigation=plan.waitForURL(u=>u.searchParams.get('check_channel')===channel,{waitUntil:'load'});channelNavigation.catch(()=>{});await plan.locator('.check-plan-channels a[href*="check_channel='+channel+'"]').tap();await channelNavigation;const form=plan.locator('[data-check-plan-form]');await form.waitFor();check(new URL(plan.url()).pathname===(app==='manager'?'/vereinsverwaltung/':'/')&&await form.locator('[name="plan[channel]"]').inputValue()===channel,'an actual channel tap stays in its current controller and selects the real channel');
   check((await plan.locator('.social-check-editor').textContent()).includes(channel==='meta'?t('Meta wird rund um die Uhr im gewählten Intervall abgeglichen.','Meta syncs around the clock at the selected interval.'):t('StadtLand.Funk wird tagsüber in jeder Stunde zu einer neu zufällig gewählten Zeit abgeglichen.','StadtLand.Funk syncs at a newly randomized time in every daytime hour.')),'actual schedule explains Meta 24/7 and randomized hourly personal daytime checks');
   check(await form.locator('[name="plan[day_start]"]').count()===(channel==='stadtlandfunk'?1:0)&&await form.locator('[name="plan[day_end]"]').count()===(channel==='stadtlandfunk'?1:0)&&await form.locator('[name="plan[midday]"]').count()===0,'only the personal channel has an explicit daytime span and no old two-or-three-window control');
   const raw=channel==='meta'?{'plan[interval_seconds]':' 601 '}:{'plan[day_start]':'9','plan[day_end]':'23'};
   for(const [name,value] of Object.entries(raw))await form.locator('[name="'+name+'"]').fill(value);
   await form.locator('[name="plan[enabled]"]').selectOption('0');
   const original=await fields(plan);const firstVersion=Number(original['plan[version]']);
   // A second actual controller request commits a new plan while this untouched form remains stale.
   const competing={...original,plan_key:randomBytes(16).toString('hex')};competing[channel==='meta'?'plan[interval_seconds]':'plan[day_start]']=channel==='meta'?'900':'8';
   const competingResponse=await c.request.post(plan.url(),{form:competing});check(competingResponse.ok(),'an independent real controller request advances the selected schedule');
   const rejected=postResponse(plan);await form.getByRole('button',{name:t('Zeiten speichern','Save schedule'),exact:true}).tap();check((await rejected).status()===422,'the actual stale schedule POST is rejected');await waitText(plan,t('Abrufplan inzwischen geändert. Bitte neu laden.','The sync schedule has changed. Please reload it.'));
   check(JSON.stringify(await fields(plan))===JSON.stringify(original),'actual stale failure preserves every raw field, original version, context and key');
   const inspect=postResponse(plan);await form.getByRole('button',{name:t('Ergebnis prüfen','Check result'),exact:true}).tap();await inspect;
   check(await plan.locator('[data-check-plan-original]').count()===0&&JSON.stringify(await fields(plan))===JSON.stringify(original),'pure original inspection neither accepts the stale form nor replaces any original input');
   const readLink=plan.getByRole('link',{name:t('Gespeicherten Plan getrennt prüfen','Check saved plan separately'),exact:true});const readPromise=plan.waitForEvent('popup');await readLink.tap();const read=await readPromise;await read.waitForLoadState('load');
   check(Number((await fields(read))['plan[version]'])===firstVersion+1&&JSON.stringify(await fields(plan))===JSON.stringify(original),'separate pure current lookup observes the competing saved plan while retaining the failed original');await read.close();
   const prepareResponse=postResponse(plan);await form.getByRole('button',{name:t('Aktuellen Stand vorbereiten','Prepare current version'),exact:true}).tap();await prepareResponse;
   await waitText(plan,t('Aktueller Stand vorbereitet. Zum Speichern ausdrücklich bestätigen.','Current version prepared. Confirm explicitly to save.'));
   const prepared=await fields(plan);check(prepared.plan_key!==original.plan_key&&Number(prepared['plan[version]'])===firstVersion+1,'conscious preparation creates a new intention against the actual current version');
   check(Object.entries(original).every(([name,value])=>name==='plan_key'||name==='plan[version]'||prepared[name]===value),'conscious preparation preserves every other raw original field');
   const reviewUnaccepted=await c.request.get(url(app,{check_channel:channel,check_request:prepared.plan_key}));check(reviewUnaccepted.ok()&&!(await reviewUnaccepted.text()).includes('data-check-plan-original='),'preparation and lookup create no saved confirmation');
   if(channel==='meta'){
    await c.setExtraHTTPHeaders({'X-Own-Plan-Sql-Failure':'once'});const failed=postResponse(plan);await form.getByRole('button',{name:t('Zeiten speichern','Save schedule'),exact:true}).tap();check((await failed).status()===503,'an actual SQL receipt failure returns an unconfirmed result');await c.setExtraHTTPHeaders({});await waitText(plan,t('Abrufplan nicht bestätigt. Ursprüngliche Angaben behalten und Ergebnis prüfen.','Sync schedule unconfirmed. Keep the original values and check the result.'));
    check(JSON.stringify(await fields(plan))===JSON.stringify(prepared),'actual SQL failure retains the complete original correction form');
   }
   const saveResponse=postResponse(plan);await form.getByRole('button',{name:t('Zeiten speichern','Save schedule'),exact:true}).tap();check((await saveResponse).ok(),'explicit corrected schedule save succeeds');await plan.locator('[data-check-plan-original="'+prepared.plan_key+'"]').waitFor();
   check((await plan.locator('[data-check-plan-original]').textContent()).includes(String(firstVersion+2)),'the accepted original identifies its own actual new version');
   const replay=await c.request.post(plan.url(),{form:prepared});check(replay.ok()&&(await replay.text()).includes('data-check-plan-original="'+prepared.plan_key+'"'),'exact real HTTP replay returns the same original schedule confirmation');
   const jsonReview=await c.request.post(plan.url(),{form:{...prepared,plan_review:'1'},headers:{Accept:'application/json'}});const jsonOriginal=await jsonReview.json();check(jsonReview.ok()&&jsonOriginal.ok===true&&jsonOriginal.result?.key===prepared.plan_key&&jsonOriginal.result?.found===true,'actual JSON inspection returns the same committed original in the current controller');
   const changed={...prepared};changed[channel==='meta'?'plan[interval_seconds]':'plan[day_start]']=channel==='meta'?'602':'10';const jsonChanged=await c.request.post(plan.url(),{form:changed,headers:{Accept:'application/json'}});const jsonDenied=await jsonChanged.json();check(jsonChanged.status()===422&&jsonDenied.ok===false&&typeof jsonDenied.error==='string'&&jsonDenied.result===null,'actual JSON error cannot confirm edited fields under an accepted original key');
   await plan.locator('[data-check-plan-history]>summary').tap();const historyLink=plan.locator('[data-check-plan-history] a[href*="check_request='+prepared.plan_key+'"]');const historyPromise=plan.waitForEvent('popup');await historyLink.tap();const history=await historyPromise;await history.waitForLoadState('load');check(await history.locator('[data-check-plan-original="'+prepared.plan_key+'"]').count()===1&&await history.locator('[data-check-plan-form]').count()===0,'the actual generated original-history link reaches a pure original view through the current controller route');check(JSON.stringify(await fields(plan))===JSON.stringify(prepared),'actual separate original-history navigation retains the original editor inputs, version and key');await history.close();
   const originalRequest=await c.request.get(url(app,{check_channel:channel,check_request:original.plan_key}));check(originalRequest.ok()&&!(await originalRequest.text()).includes('data-check-plan-original='),'accepting the prepared version does not confirm the older refused request');
   const acceptedLookup=await c.request.get(url(app,{check_channel:channel,check_request:prepared.plan_key}));check(acceptedLookup.ok()&&(await acceptedLookup.text()).includes('data-check-plan-original="'+prepared.plan_key+'"'),'pure GET independently reopens the actual committed original');
   const forged='own-forged-plan-'+profile;const denied=await c.request.post(plan.url(),{form:{...prepared,csrf:'wrong','plan[interval_seconds]':forged},maxRedirects:0});check(denied.status()>=400&&!(await denied.text()).includes(forged),'a forged CSRF correction does not echo untrusted original fields');
   const nextField=channel==='meta'?'plan[interval_seconds]':'plan[day_start]';await form.locator('[name="'+nextField+'"]').fill(channel==='meta'?' 602 ':'10');const changedForm=await fields(plan);const nextRejected=postResponse(plan);await form.getByRole('button',{name:t('Zeiten speichern','Save schedule'),exact:true}).tap();check((await nextRejected).status()===422,'editing an accepted form cannot repurpose its original intention');await waitText(plan,t('Abrufplankennung gehört zu anderen ursprünglichen Angaben.','The sync schedule key belongs to different original values.'));
   check(JSON.stringify(await fields(plan))===JSON.stringify(changedForm),'the complete consciously changed original form survives its rejection');
   const nextPreparedResponse=postResponse(plan);await form.getByRole('button',{name:t('Aktuellen Stand vorbereiten','Prepare current version'),exact:true}).tap();check((await nextPreparedResponse).ok(),'a further conscious change can be prepared against the actual current plan');await waitText(plan,t('Aktueller Stand vorbereitet. Zum Speichern ausdrücklich bestätigen.','Current version prepared. Confirm explicitly to save.'));
   const nextPrepared=await fields(plan);check(nextPrepared.plan_key!==prepared.plan_key&&nextPrepared[nextField]===changedForm[nextField]&&Number(nextPrepared['plan[version]'])===firstVersion+2,'the further preparation retains entered raw values and obtains a distinct current intention');
   const nextSaved=postResponse(plan);await form.getByRole('button',{name:t('Zeiten speichern','Save schedule'),exact:true}).tap();check((await nextSaved).ok(),'the consecutive explicit save succeeds');await plan.locator('[data-check-plan-original="'+nextPrepared.plan_key+'"]').waitFor();
   const oldOriginal=await c.request.get(url(app,{check_channel:channel,check_request:prepared.plan_key}));check(oldOriginal.ok()&&(await oldOriginal.text()).includes(t('Ursprüngliche Fassung '+(firstVersion+2)+' gespeichert.','Original version '+(firstVersion+2)+' saved.')),'the previous actual original remains at its own version after the later explicit save');
   check(await plan.locator('[data-check-plan-history] .check-plan-history>a').count()===(js?3:6),'actual own change history remains bounded to six original entries');

  }
  await plan.waitForLoadState('load');await plan.evaluate(()=>document.fonts.ready);
  for(const width of [320,390,820,1440])for(const scale of [1,2]){
   viewports++;await plan.setViewportSize({width,height:900});await plan.evaluate(scale=>document.documentElement.style.fontSize=scale===2?'200%':'',scale);
   const fit=await plan.evaluate(()=>({scroll:document.documentElement.scrollWidth,width:innerWidth,body:document.body.scrollWidth}));if(fit.scroll>fit.width+1)console.log('Actual page overflow',profile,width,scale,JSON.stringify(fit),JSON.stringify(await plan.evaluate(()=>[...document.querySelectorAll('body *')].map(n=>{const r=n.getBoundingClientRect();return{tag:n.tagName,cls:n.className,left:r.left,right:r.right,width:r.width};}).filter(n=>n.right>innerWidth+1||n.left< -1).slice(0,15))));check(fit.scroll<=fit.width+1,'actual schedule view fits '+profile+'/'+width+'/'+scale);
   const bad=await plan.locator('.social-check-editor').evaluate(root=>[...root.querySelectorAll('button,a,summary,input:not([type=hidden]),select')].map(node=>{const r=node.getBoundingClientRect(),s=getComputedStyle(node);return{tag:node.tagName,name:node.name||'',label:node.textContent.trim().slice(0,70),width:r.width,height:r.height,left:r.left,right:r.right,font:parseFloat(s.fontSize)};}).filter(r=>r.width!==0&&r.height!==0&&(r.height<43||r.font<16||r.left< -1||r.right>innerWidth+1)));if(bad.length)console.log('Actual unreadable controls',profile,width,scale,JSON.stringify(bad));check(bad.length===0,'actual schedule controls remain readable, touchable and within the viewport '+profile+'/'+width+'/'+scale);
  }
  check(await composer.locator('[name=reply_text]').inputValue()===unsent&&await composer.locator('[name=human_key]').inputValue()===humanKey,'all schedule successes, failures and pure inspections retain the original unsent reply');
  check(dialogs.length===0,'all conscious native plan submissions and separate reads avoid an unnecessary discard confirmation');
  if(process.env.DVM_BROWSER_ARTIFACT_DIR&&app==='manager'&&locale==='de'&&js){await plan.setViewportSize({width:390,height:900});await plan.evaluate(()=>document.documentElement.style.fontSize='16px');await plan.screenshot({path:process.env.DVM_BROWSER_ARTIFACT_DIR+'/check-plan-manager-de-normal.png',fullPage:true});await plan.setViewportSize({width:1440,height:900});await plan.evaluate(()=>document.documentElement.style.fontSize='200%');}
  if(process.env.DVM_BROWSER_ARTIFACT_DIR){fs.mkdirSync(process.env.DVM_BROWSER_ARTIFACT_DIR,{recursive:true,mode:0o700});await plan.screenshot({path:process.env.DVM_BROWSER_ARTIFACT_DIR+'/check-plan-'+profile.replaceAll(':','-')+'.png',fullPage:true});}
  await c.close();
 }
 check(posts===120,'all eight profiles performed exactly the intended 120 actual page form POSTs');
 check(profiles===8&&viewports===64,'all eight actual native/integrated DE/EN JS/NoJS profiles and 64 display states completed');check(external===0&&errors.length===0,'actual schedule profiles have no external requests or page script errors');
 const result={suite:'social-check-plan-browser',checks,profiles,viewport_states:viewports,page_posts:posts,external_actions:external,javascript_errors:errors.length};if(process.env.DVM_BROWSER_ARTIFACT_DIR)fs.writeFileSync(process.env.DVM_BROWSER_ARTIFACT_DIR+'/result.json',JSON.stringify(result,null,2));console.log(JSON.stringify(result));
}catch(error){if(process.env.DVM_BROWSER_ARTIFACT_DIR){fs.mkdirSync(process.env.DVM_BROWSER_ARTIFACT_DIR,{recursive:true,mode:0o700});fs.writeFileSync(process.env.DVM_BROWSER_ARTIFACT_DIR+'/failure.json',JSON.stringify({error:String(error.stack),checks,profiles,posts,external},null,2),{mode:0o600});for(const c of browser.contexts())for(const page of c.pages())try{await page.screenshot({path:process.env.DVM_BROWSER_ARTIFACT_DIR+'/failure-'+c.pages().indexOf(page)+'.png',fullPage:true});}catch{}}throw error;}finally{await browser.close();}
