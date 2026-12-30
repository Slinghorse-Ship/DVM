import assert from 'node:assert/strict';
import {readFile,mkdir,writeFile} from 'node:fs/promises';
import {execFileSync} from 'node:child_process';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const f=JSON.parse(await readFile(process.env.DVM_SOCIAL_MONTH_FIXTURE,'utf8'));
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||undefined});
const out=process.env.DVM_SOCIAL_MONTH_OUTPUT||'.local/browser-tests/social-month';await mkdir(out,{recursive:true});
let checks=0,views=0,posts=0;const errors=[],external=[];
const check=(ok,label)=>{assert(ok,label);checks++;};
const language=locale=>execFileSync(f.php[0],[...f.php.slice(1),'vereinsverwaltung/tests/support/social-month-browser-state.php',locale],{stdio:'pipe'});
try{
 for(const locale of ['de','en'])for(const mode of ['native','integrated'])for(const js of [true,false]){
  language(locale);const ctx=await browser.newContext({viewport:{width:1440,height:1050},hasTouch:true,javaScriptEnabled:js,serviceWorkers:'block'});
  await ctx.route('**/*',r=>{if(new URL(r.request().url()).origin!==f.origin){external.push(r.request().url());return r.abort();}if(r.request().method()==='POST'){posts++;return r.abort();}return r.continue();});
  const page=await ctx.newPage();page.on('pageerror',e=>errors.push(e.message));
  await page.goto(f.origin+'/own-test-enter?mode='+mode,{waitUntil:'load'});await page.locator('.social-planner').waitFor();
  const base=new URL(page.url());base.searchParams.set('planning_view','month');base.searchParams.set('plan_month','2026-11');await page.goto(base.href,{waitUntil:'load'});
  check(await page.locator('.social-plan-day').count()===42,'all six Monday-first weeks visible');check(await page.locator('[data-plan-job]').count()===f.month_jobs,'every original, automatic preparation and adjacent-day job visible');
  check(await page.locator('[data-plan-kind="post"] .kind-post').count()>0&&await page.locator('[data-plan-kind="story"] .kind-story').count()>0&&await page.locator('[data-plan-kind="reel"] .kind-reel').count()>0,'Post Story and Reel each have a separate visible format badge');
  check(await page.locator('[data-plan-step="automation"]').count()===3,'all prepared, future and paused automatic Story plans visible');
  const prepared=page.locator('[data-plan-step="automation"].state-prepared');check((await prepared.innerText()).includes(locale==='en'?'approval required':'Freigabe fehlt'),'automatic draft is explicitly awaiting approval');
  check(await page.locator('[data-plan-channel="facebook"]').count()===6&&await page.locator('[data-plan-channel="instagram"]').count()===6,'published-channel distinction retains exact independent counts');
  const cards=page.locator('[data-plan-job]');check(await cards.filter({has:page.locator('strong',{hasText:f.first_title})}).count()===4,'exact original titles survive later current editorial changes and boundary fixtures');
  check(await page.locator('.social-plan-filter-options').getAttribute('open')===null,'filters start compact without hiding the selected month');
  for(const width of [320,820,1440])for(const zoom of [1,2]){
   await page.setViewportSize({width,height:1100});await page.evaluate(z=>document.documentElement.style.fontSize=z===2?'200%':'',zoom);
   const fit=await page.locator('.social-planner').evaluate(e=>({overflow:document.documentElement.scrollWidth>innerWidth+2,right:e.getBoundingClientRect().right,width:innerWidth,wide:[...document.querySelectorAll('body *')].filter(x=>x.getClientRects().length&&!x.closest('.social-plan-scroll')&&getComputedStyle(x).visibility!=='hidden'&&x.getBoundingClientRect().right>innerWidth+2).map(x=>({tag:x.tagName,cls:x.className,right:x.getBoundingClientRect().right,text:x.textContent.slice(0,50)})).slice(-16),small:[...e.querySelectorAll('a,input:not([type=hidden]):not([type=checkbox]),select,button,summary,.social-plan-previews')].filter(x=>x.getClientRects().length).filter(x=>parseFloat(getComputedStyle(x).fontSize)<16||x.getBoundingClientRect().height<44).map(x=>({text:x.textContent.slice(0,40),height:x.getBoundingClientRect().height,font:getComputedStyle(x).fontSize}))}));
   if(fit.overflow)await page.screenshot({path:out+'/overflow-'+mode+'-'+locale+'-'+width+'-'+zoom+'.png',fullPage:true});check(!fit.overflow&&fit.right<=fit.width+2,'calendar scroll stays inside actual viewport '+JSON.stringify(fit));check(!fit.small.length,'all actual controls and format cards remain touchable and readable '+JSON.stringify(fit));views++;
   await page.locator('.social-plan-previews').tap();check(await page.locator('.social-plan-card img').first().isVisible(),'native preview switch reveals protected images without JavaScript');await page.locator('.social-plan-previews').tap();check(!await page.locator('.social-plan-card img').first().isVisible(),'compact calendar returns without losing original jobs');
   await page.locator('.social-plan-filter-options>summary').focus();await page.keyboard.press('Enter');
   const formFit=await page.locator('.social-plan-filters').evaluate(e=>({overflow:document.documentElement.scrollWidth>innerWidth+2,small:[...e.querySelectorAll('label,input:not([type=hidden]),select,button')].filter(x=>x.getClientRects().length).filter(x=>parseFloat(getComputedStyle(x).fontSize)<16||(['INPUT','SELECT','BUTTON'].includes(x.tagName)&&x.getBoundingClientRect().height<44)).map(x=>({text:x.textContent.slice(0,30),font:getComputedStyle(x).fontSize,height:x.getBoundingClientRect().height}))}));check(!formFit.overflow&&!formFit.small.length,'expanded original month filters fit touch and 200 percent text '+JSON.stringify(formFit));
   await page.locator('.social-plan-filter-options>summary').focus();await page.keyboard.press('Enter');
   const region=page.locator('.social-plan-scroll');
   const layout=await region.evaluate(e=>{
    const grid=getComputedStyle(e.querySelector('.social-plan-grid'));
    return {stacked:grid.display==='flex'&&grid.flexDirection==='column',range:e.scrollWidth-e.clientWidth,columns:grid.gridTemplateColumns.split(' ').length};
   });
   if(width===320){
    check(layout.stacked&&layout.range===0,'phone calendar lists active days without horizontal scrolling');
    await region.focus();
    for(let i=0;i<f.month_jobs;i++){
     await page.keyboard.press('Tab');
     check(await cards.nth(i).evaluate(a=>{
      const r=a.getBoundingClientRect();
      return document.activeElement===a&&a.matches(':focus-visible')&&r.left>=-1&&r.right<=innerWidth+1&&r.bottom>0&&r.top<innerHeight;
     }),mode+' phone keyboard reaches visible calendar entry '+(i+1));
    }
   }else if(!layout.stacked){
    check(layout.columns===7,'grid shows all seven weekday columns');
    if(layout.range>0){
     await region.focus();
     await page.keyboard.press('ArrowRight');
     await page.waitForFunction(()=>document.querySelector('.social-plan-scroll').scrollLeft>0);
     check(await region.evaluate(e=>e.scrollLeft>0),'keyboard scrolls an overflowing weekday grid');
    }
   }
  }
  await page.setViewportSize({width:1440,height:1050});await page.evaluate(()=>document.documentElement.style.fontSize='');
  if(locale==='de'&&mode==='integrated'&&js){await page.evaluate(()=>{document.activeElement?.blur();window.scrollTo(0,0);document.querySelector('.social-plan-scroll').scrollLeft=0;});await page.screenshot({path:out+'/social-hub-monatsanzeige.png',fullPage:false,animations:'disabled'});await page.setViewportSize({width:390,height:1050});await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:out+'/social-hub-monatsanzeige-mobil.png',fullPage:false,animations:'disabled'});await page.setViewportSize({width:1440,height:1050});}
  await prepared.tap();await page.locator('#social-image-editor').waitFor({state:'visible'});if(js)await page.waitForFunction(()=>!!document.querySelector('[data-canvas-editor]')?.studio);check((new URL(page.url()).searchParams.get(mode==='integrated'?'native_item':'item'))===f.prepared_story&&(await page.locator('#social-compose input[name=title]').inputValue())==='Story vor dem Kulturabend'&&await page.locator('[data-story-editor-details]').evaluate(node=>!node.open),'prepared automatic Story opens its actual artwork and retains its exact new unapproved draft');await page.goto(base.href,{waitUntil:'load'});
  const original=page.locator('[data-plan-job="'+f.original_job+'"]');await original.focus();await page.keyboard.press('Enter');await page.locator('#social-compose input[name=title]').waitFor({state:'visible'});check((new URL(page.url()).searchParams.get(mode==='integrated'?'native_item':'item'))===f.original_item&&(await page.locator('#social-compose input[name=title]').inputValue())==='Späterer unfreigegebener Entwurf','keyboard opens the exact current editor while the calendar retains its original publication title');
  await page.locator('a[href*="planning_view=month"]').first().tap();await page.locator('.social-planner').waitFor();check(new URL(page.url()).searchParams.get('plan_month')==='2026-11'&&await page.locator('[name=plan_month]').inputValue()==='2026-11','back link retains the actual selected month');
  await page.locator('.social-plan-filter-options>summary').focus();await page.keyboard.press('Enter');await page.locator('[name=plan_step]').selectOption('automation');
  const monthReady=async month=>{
   await page.waitForURL(u=>u.searchParams.get('plan_step')==='automation'&&u.searchParams.get('plan_month')===month,{waitUntil:'load'});
   await page.waitForFunction(expected=>{
    const form=document.querySelector('.social-plan-filters');
    return form?.elements.plan_month?.value===expected&&form.elements.plan_step?.value==='automation'&&form.closest('.social-planner').querySelector('.social-plan-grid');
   },month);
  };
  const planIds=()=>cards.evaluateAll(nodes=>nodes.map(node=>node.dataset.planJob));
  await page.locator('.social-plan-filters button').tap();
  await monthReady('2026-11');
  const filtered=await planIds();
  check(filtered.length===3&&new Set(filtered).size===3,'actual GET form filters automatic Story preparation in both controllers');
  await page.locator('a[rel=next]').tap();
  await monthReady('2026-12');
  check(await page.locator('[name=plan_step]').inputValue()==='automation','month navigation retains the chosen planning step');
  await page.locator('a[rel=prev]').tap();
  await monthReady('2026-11');
  const restored=await planIds();
  check(restored.length===3&&restored.every((id,i)=>id===filtered[i]),'return restores all exact original automatic plans');
  const bad=new URL(base);bad.searchParams.set('plan_month','2026-13');const response=await page.goto(bad.href,{waitUntil:'load'});check(response.status()===422&&await page.locator('.social-plan-grid').count()===0&&(await page.locator('.social-planner').innerText()).includes('2026-13'),'bad month retains literal criteria with an explicit 422 recovery');
  await ctx.unrouteAll({behavior:'wait'});await ctx.close();console.log(JSON.stringify({profile:locale+' '+mode+' '+js,views,checks}));
 }
 check(posts===0&&external.length===0&&errors.length===0,'month routine makes no external request or business POST and has no script errors '+errors.join(';'));
 const result={suite:'social-month-browser',checks,views,profiles:8,business_posts:posts,external_requests:external.length,script_errors:errors.length,source:'Actual manager UI with explicitly synthetic originals in an isolated test database'};await writeFile(out+'/results.json',JSON.stringify(result,null,2));console.log(JSON.stringify(result));
}finally{language('de');await browser.close();}
