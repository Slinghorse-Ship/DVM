import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(0,'utf8')),{chromium}=await import(process.env.PLAYWRIGHT_MODULE),browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});let checks=0,external=0,accepted=0,posts=0,views=0;const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};
async function login(context,role,origin){
 const p=await context.newPage();
 p.setDefaultTimeout(15000);
 await p.goto(origin+'/login',{waitUntil:'domcontentloaded'});
 await p.locator('[name=email]').fill(f.accounts[role].email);
 await p.locator('[name=password]').fill(f.password);
 await Promise.all([
   p.waitForResponse(r=>r.request().method()==='POST'&&new URLSearchParams(r.request().postData()||'').get('operation')==='login'),
   p.waitForURL(u=>u.origin===origin&&!/^\/login\/?$/.test(u.pathname),{waitUntil:'domcontentloaded'}),
   p.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).press('Enter')
 ]);
 await p.locator('main').first().waitFor({state:'attached'});
 check(await p.locator('form [name=operation][value=login]').count()===0,'left the login form');
 return p;
}
async function fit(p,label){try{await p.waitForFunction(()=>document.documentElement.scrollWidth<=innerWidth+1,null,{timeout:3000});}catch(error){await p.screenshot({path:'/workspace/kulturhus-gen74-overflow.png',fullPage:true});throw Error(label+' horizontal overflow');}const issues=await p.locator('#fints-schedule :is(button,select,summary,.btn)').evaluateAll(ns=>ns.filter(n=>n.getClientRects().length&&(n.getBoundingClientRect().height<43.5||parseFloat(getComputedStyle(n).fontSize)<15.5)).map(n=>n.outerHTML.slice(0,80)));check(!issues.length,label+' actual touch/font sizing '+JSON.stringify(issues));views++;}
async function submit(p){const form=p.locator('[data-fints-schedule-form]'),marker='schedule-'+Math.random().toString(16).slice(2);await form.evaluate((n,m)=>n.dataset.ownScheduleRequest=m,marker);const response=p.waitForResponse(r=>r.request().method()==='POST'&&new URLSearchParams(r.request().postData()||'').get('action')==='fints-schedule-save');await form.getByRole('button').click();const r=await response;posts++;check(r.status()===303,'actual schedule setting accepted');await p.locator('[data-own-schedule-request="'+marker+'"]').waitFor({state:'detached'});accepted++;return r;}
try{let index=0;for(const profile of f.data.profiles){const origin=f.origins[profile.app],context=await browser.newContext({javaScriptEnabled:profile.js,serviceWorkers:'block',viewport:{width:390,height:1000},extraHTTPHeaders:{'X-Owned-Finance-Help-Client':String(++index)}});await context.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():(external++,r.abort()));const p=await login(context,'admin',origin);await p.goto(origin+'/account?section=language',{waitUntil:'domcontentloaded'});const language=p.locator('form:has([name=operation][value=select-language])');
 const choice=language.locator('[name=interface_locale]');
 await choice.selectOption(profile.locale);
 const [submitted]=await Promise.all([
   p.waitForResponse(r=>r.request().method()==='POST'&&new URLSearchParams(r.request().postData()||'').get('operation')==='select-language'),
   p.waitForNavigation({waitUntil:'domcontentloaded'}),
   language.getByRole('button').press('Enter')
 ]);
 check(new URLSearchParams(submitted.request().postData()).get('interface_locale')===profile.locale,
   profile.tag+' selected language submitted');
 check(await choice.inputValue()===profile.locale,profile.tag+' selected language saved, response '+submitted.status());
 const path=origin+'/vereinsverwaltung/?view=finance&tab=bank&account='+profile.account;const response=await p.goto(path,{waitUntil:'domcontentloaded'});await p.locator('[data-fints-schedule-form]').waitFor();check(response.status()===200,profile.tag+' actual selected bank');
 const expectedHeading=profile.locale==='en'?'Automatic bank retrieval':'Automatischer Umsatzabruf';
 const heading=p.locator('#fints-schedule h2');
 check(await heading.isVisible() && (await heading.innerText())===expectedHeading,profile.tag+' actual personal language');
 check(await p.locator('[data-fints-schedule-row]').getAttribute('data-fints-schedule-row')===profile.mapping,profile.tag+' only selected bank mapping');if(profile.last_state)check((await p.locator('[data-fints-schedule-bank-message]').innerText())==='Own complete bank message <&> 🙂',profile.tag+' literal escaped bank status original');
 for(const [width,font]of[[320,16],[320,32],[1280,32]]){await p.setViewportSize({width,height:1000});await p.evaluate(font=>document.documentElement.style.fontSize=font+'px',font);await fit(p,profile.tag+' '+width+'/'+font);}
 await p.locator('[data-fints-schedule-form] [name=enabled]').selectOption('0');const original=await p.locator('[data-fints-schedule-form]').evaluate(n=>Object.fromEntries(new FormData(n)));await submit(p);check(new URL(p.url()).searchParams.get('account')===profile.account&&new URL(p.url()).hash==='#fints-schedule',profile.tag+' setting returns to original bank and schedule');check(await p.locator('[data-fints-schedule-form] [name=schedule_version]').inputValue()==='1'&&await p.locator('[data-fints-schedule-form] [name=enabled]').inputValue()==='0',profile.tag+' deliberate pause saved once');
 const {enabled,...withoutEnabled}=original;for(const [label,body,status]of[['stale',original,409],['whole',{...withoutEnabled,'enabled[whole]':'Own complete unsupported schedule choice'},422],['unknown',{...original,enabled:'Own complete unavailable schedule choice'},422],['other-account',{...original,account_id:'Own other account'},409]]){const refused=await context.request.post(path,{form:body,headers:{Origin:origin},maxRedirects:0});posts++;check(refused.status()===status,profile.tag+' actual '+label+' refusal '+refused.status());const html=await refused.text();check(html.includes('data-fints-schedule-original')&&html.includes('data-fints-schedule-error'),profile.tag+' whole rejected original visible '+label);}
 await p.goto(path,{waitUntil:'domcontentloaded'});check(await p.locator('[data-fints-schedule-form] [name=schedule_version]').inputValue()==='1',profile.tag+' refusals do not change accepted version');await p.locator('[data-fints-schedule-form] [name=enabled]').selectOption('1');await submit(p);check(await p.locator('[data-fints-schedule-form] [name=schedule_version]').inputValue()==='2'&&await p.locator('[data-fints-schedule-form] [name=enabled]').inputValue()==='1',profile.tag+' explicit current resume saved once');if(profile.tag==='front-js-de')await p.locator('#fints-schedule').screenshot({path:'/workspace/kulturhus-gen74-schedule-front-js-de.png'});
 const href=await p.locator('[data-fints-schedule-connect]').getAttribute('href'),target=new URL(href,origin);check(target.searchParams.get('account')===profile.account&&target.searchParams.get('fints')==='1',profile.tag+' bank approval link keeps actual account');const destination=await p.goto(target.href,{waitUntil:'domcontentloaded'});await p.locator('[data-fints-workspace]').waitFor();check(destination.status()===200,profile.tag+' actual bank dialog destination opens');check(external===0,profile.tag+' no external requests');await context.close();console.log(JSON.stringify({profile:profile.tag,checks,views,actual_posts:posts,accepted,external_requests:external}));}
 const context=await browser.newContext({javaScriptEnabled:false,serviceWorkers:'block',extraHTTPHeaders:{'X-Owned-Finance-Help-Client':'9'}}),origin=f.origins.front;await context.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():(external++,r.abort()));const p=await login(context,'reader',origin);await p.goto(origin+'/vereinsverwaltung/?view=finance&tab=bank&account='+f.data.profiles[0].account,{waitUntil:'domcontentloaded'});await p.locator('#fints-schedule').waitFor();check(await p.locator('#fints-schedule form').count()===0,'actual reader sees status without setting controls');await context.close();const result={profiles:index,checks,views,actual_posts:posts,accepted,external_requests:external};fs.writeFileSync(f.root+'/fints-schedule-results.json',JSON.stringify(result));console.log(JSON.stringify({suite:'fints-schedule-browser',...result}));
}finally{await browser.close();}
