import fs from 'node:fs';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const fixture=JSON.parse(fs.readFileSync(process.argv[2]));
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});
let checks=0,views=0,external=0,financialPosts=0;
const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};
async function go(page,url){const response=await page.goto(url,{waitUntil:'networkidle'});check(response.status()===200,'actual authenticated financial page');}
async function layout(page,label){
 for(const width of [320,390,820])for(const size of [16,32]){
  await page.setViewportSize({width,height:1000});await page.evaluate(s=>document.documentElement.style.fontSize=s+'px',size);await page.evaluate(()=>document.fonts.ready);
  const boxes=await page.locator('.finance-process-steps a').evaluateAll(es=>es.map(a=>{const label=a.querySelector('strong'),b=a.getBoundingClientRect(),l=label.getBoundingClientRect();return{x:b.x,y:b.y,right:b.right,bottom:b.bottom,width:b.width,height:b.height,font:parseFloat(getComputedStyle(label).fontSize),inside:l.left>=b.left&&l.right<=b.right+1&&label.scrollWidth<=label.clientWidth+1};}));
  check(boxes.every(b=>Math.abs(b.font-size)<.1),label+' actual text enlargement');
  check(boxes.every(b=>b.width>=44&&b.height>=44&&b.inside),label+' whole readable touch targets');
  check(boxes.every((a,i)=>boxes.every((b,j)=>i===j||Math.min(a.right,b.right)-Math.max(a.x,b.x)<=1||Math.min(a.bottom,b.bottom)-Math.max(a.y,b.y)<=1)),label+' distinct step targets');
  await page.waitForFunction(()=>document.documentElement.scrollWidth<=innerWidth+1,null,{timeout:3000});check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),label+' page fits '+width+'/'+size);views++;
 }
 await page.evaluate(()=>document.documentElement.style.fontSize='16px');await page.setViewportSize({width:390,height:1000});
}
try{
 const selected=process.env.DVM_FINANCE_PROCESS_CASE;if(selected!=='foreign'&&selected&&!fixture.data.profiles.some(p=>p.name===selected))throw Error('Unknown finance process profile');
 for(const profile of fixture.data.profiles){
  if(selected&&profile.name!==selected)continue;console.log('Actual receipt navigation '+profile.name+' '+profile.role);
  const origin=fixture.origins[profile.app],context=await browser.newContext({javaScriptEnabled:profile.js,viewport:{width:390,height:1000},hasTouch:true}),page=await context.newPage();const errors=[];
  let languagePosts=0;
  await context.route('**/*',route=>{
   const request=route.request(),url=new URL(request.url());
   if(url.origin!==origin){external++;return route.abort();}
   if(request.method()==='POST'&&url.pathname.startsWith('/vereinsverwaltung/')){
    const form=new URLSearchParams(request.postData()||'');
    if(languagePosts===0&&url.pathname==='/vereinsverwaltung/'&&url.searchParams.get('view')==='settings'
      &&url.searchParams.get('tab')==='account'&&url.searchParams.get('account_native')==='1'
      &&form.get('action')==='account-native'&&form.get('operation')==='select-language'
      &&form.get('interface_locale')===profile.locale){languagePosts++;return route.continue();}
    financialPosts++;return route.abort();
   }
   return route.continue();
  });
  page.on('pageerror',error=>errors.push(error.message));
  await go(page,origin+'/login');await page.locator('[name=email]').fill(fixture.accounts[profile.role].email);await page.locator('[name=password]').fill(fixture.password);await page.getByRole('button',{name:'Anmelden und Vereinsmanager öffnen',exact:true}).click();
  await go(page,origin+'/account?section=language#account-language');const language=page.locator('form').filter({has:page.locator('[name=operation][value=select-language]')});await language.locator('[name=interface_locale]').selectOption(profile.locale);await language.getByRole('button').click();await page.waitForLoadState('networkidle');check(await page.locator('html').getAttribute('lang')===profile.locale,'actual personal language preference is selected');
  check(languagePosts===1,'only the requested personal language change was submitted to account settings');
  let keyboard=false;
  for(const row of fixture.data.cases){
   if(row.state==='open')console.log('Actual source '+row.kind+' in '+profile.name);
   const scope={view:'finance',tab:'receipts',entry:row.id,account:fixture.data.account,bank_page:'3',bank_q:'Own literal bank scope <em>0</em> ä🙂'};
   await go(page,origin+'/vereinsverwaltung/?'+new URLSearchParams(scope));const process=page.locator('.finance-process');await process.waitFor();const closed=['paid','reversed','cancelled'].includes(row.state),labels=profile.locale==='en'?['Document','Review',closed?'History':'Payment']:['Beleg','Prüfen',closed?'Verlauf':'Zahlung'];if(row.kind!=='expense')labels.splice(1,1);
   check(JSON.stringify(await process.locator('strong').allTextContents())===JSON.stringify(labels),'actual '+row.kind+'/'+row.state+' uses its own localized steps');check(await process.getByRole('heading',{name:profile.locale==='en'?'Accounting document workflow':'Belegablauf',exact:true}).count()===1,'localized workflow has its actual accessible heading');
   const current=await process.locator('a').evaluateAll(es=>es.flatMap((e,i)=>e.getAttribute('aria-current')==='step'?[i+1]:[]));check(current.length===1&&current[0]===(row.kind==='expense'?(closed||row.state==='approved'?3:2):2),'actual approval and payment state select exactly one current step');check(await process.locator('form').count()===0,'reading the workflow offers no mutation form');
   await layout(page,profile.name+' '+row.kind+'/'+row.state);
   if(!keyboard){await process.locator('a').first().focus();await page.keyboard.press('Tab');check(await process.locator('a').nth(1).evaluate(e=>e===document.activeElement&&getComputedStyle(e).outlineStyle!=='none'&&parseFloat(getComputedStyle(e).outlineWidth)>=2),'keyboard reaches the next step with a visible focus outline');keyboard=true;}
   for(let index=0;index<labels.length;index++){
    await page.waitForLoadState('networkidle');const link=page.locator('.finance-process-steps a').nth(index),href=await link.getAttribute('href'),target=new URL(href,page.url());check(target.origin===origin&&target.searchParams.get('entry')===row.id&&target.searchParams.get('account')===fixture.data.account&&target.searchParams.get('bank_page')===scope.bank_page&&target.searchParams.get('bank_q')===scope.bank_q,'step retains its exact original source account and whole bank context');
    if(profile.role==='reader')check(!target.searchParams.has('transfer_new')&&!target.searchParams.has('payment_match'),'read-only steps open existing payment information');
    await link.click();try{await page.waitForURL(target.href,{waitUntil:'networkidle'});}catch(error){console.error(JSON.stringify({profile:profile.name,kind:row.kind,state:row.state,index,expected:target.href,actual:page.url()}));throw error;}const id=target.hash.slice(1);check(id&&await page.locator('[id="'+id+'"]').count()===1,'actual step target exists after its own real navigation');await page.waitForFunction(id=>{const e=document.getElementById(id);if(!e)return false;const b=e.getBoundingClientRect();return b.height>0&&b.bottom>0&&b.top<innerHeight;},id,{timeout:5000});check(await page.locator('[id="'+id+'"]').isVisible(),'actual step lands on a visible original section');
    check(new URL(page.url()).searchParams.get('entry')===row.id&&await page.locator('html').getAttribute('lang')===profile.locale,'target retains the same original document and personal language');
   }
  }
  for(const tab of ['receipts','contributions']){await go(page,origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'finance',tab}));check(await page.locator('.finance-process').count()===0,'a whole '+tab+' list does not claim a selected receipt progress');}
  await go(page,origin+'/vereinsverwaltung/?view=finance&tab=inbox');check(await page.locator('.finance-process-steps a').count()===3&&await page.locator('.finance-process-steps a[aria-current=step] .finance-process-number').innerText()==='1','actual incoming invoice list keeps its intake workflow');await layout(page,profile.name+' incoming list');
  if(profile.role==='admin'){await go(page,origin+'/vereinsverwaltung/?view=finance&tab=receipts&new_entry=1&kind=income');check(await page.locator('.finance-process').count()===0,'a new unsaved document has no invented existing-source step');await go(page,origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'finance',tab:'receipts',entry:fixture.data.cases[0].id,edit_positions:'1'}));check(await page.locator('.finance-process').count()===0,'a dedicated original position editor keeps its own editing workflow');}
  check(errors.length===0,'actual receipt navigation raises no client error');await context.close();
 }
 const origin=fixture.origins.front,foreign=await browser.newContext({viewport:{width:390,height:1000}});await foreign.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():(external++,route.abort()));const page=await foreign.newPage();await go(page,origin+'/login');await page.locator('[name=email]').fill(fixture.accounts.foreign.email);await page.locator('[name=password]').fill(fixture.password);await page.getByRole('button',{name:'Anmelden und Vereinsmanager öffnen',exact:true}).click();const denied=await page.goto(origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'finance',tab:'receipts',entry:fixture.data.cases[0].id}),{waitUntil:'networkidle'});console.log(JSON.stringify({foreign_status:denied.status(),foreign_progress:await page.locator('.finance-process').count(),foreign_private_text:(await page.locator('body').innerText()).includes(fixture.data.cases[0].title)}));check([200,403,404,422].includes(denied.status())&&await page.locator('.finance-process').count()===0&&!(await page.locator('body').innerText()).includes(fixture.data.cases[0].title),'a known foreign original has no substituted progress or private document text');await foreign.close();
 check(external===0&&financialPosts===0,'actual source navigation makes no external request or financial mutation POST');console.log(JSON.stringify({suite:'finance-process-browser',checks,views,external_actions:external,financial_posts:financialPosts}));
}catch(error){for(const context of browser.contexts())for(const page of context.pages()){await page.screenshot({path:'/workspace/kulturhus-finance-process-failure.png',fullPage:false}).catch(()=>{});console.error(JSON.stringify({url:page.url(),headings:await page.locator('h1,h2,h3').allTextContents(),alerts:await page.locator('[role=alert],.error').allTextContents(),tail:(await page.locator('body').innerText()).slice(-1000)}));}throw error;}finally{await browser.close();}
