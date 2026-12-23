import fs from 'node:fs';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const fixture=JSON.parse(fs.readFileSync(0,'utf8'));
const origin=fixture.origins.front;
assert.match(origin,/^http:\/\/localhost:\d+$/);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
const results=[],assets=new Map(),errors=[];
try{
 const ctx=await browser.newContext({serviceWorkers:'block',viewport:{width:390,height:900}});
 let signedIn=false;
 await ctx.route('**/*',async r=>{
  const request=r.request(),url=new URL(request.url());
  if(url.origin!==origin||signedIn&&request.method()!=='GET')return r.abort();
  if(/\.(css|js|mjs|png|woff2?|svg)$/.test(url.pathname)){
   if(!assets.has(url.href))assets.set(url.href,r.fetch());
   return r.fulfill({response:await assets.get(url.href)});
  }
  return r.continue();
 });
 const p=await ctx.newPage();
 p.on('pageerror',err=>errors.push([new URL(p.url()).search,err.message.slice(0,100)]));
 await p.goto(origin+'/login');
 await p.locator('[name=email]').fill(fixture.accounts.admin.email);
 await p.locator('[name=password]').fill(fixture.password);
 await Promise.all([p.waitForURL(u=>u.pathname==='/vereinsverwaltung/'),p.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).click()]);
 signedIn=true;
 const targets=new Set();
 const collect=async selector=>{
  for(const href of await p.locator(selector).evaluateAll(nodes=>nodes.map(el=>el.href))){
   const u=new URL(href);
   if(u.origin!==origin||u.pathname!=='/vereinsverwaltung/'||!u.searchParams.has('view'))continue;
   if([...u.searchParams.keys()].some(k=>!['view','tab','section','list','show_lists','status','tickets','report_kind','tax_entries','tax_review','mailbox_account','account_native','meeting','scope','unassigned','doc_mode','state','mode','locale','new_event','help_topic'].includes(k)))continue;
   u.hash='';u.searchParams.sort();targets.add(u.href);
  }
 };
 await collect('#navigation .nav-group a,#menu-search-results a,#navigation .account-link');
 assert(targets.size>40);
 for(const url of targets){
  const res=await p.goto(url);
  await collect('main nav.module-tabs a,main .language-tabs a,main [data-task-help-topic]');
  if(new URL(url).search==='?view=documents'){
   const filter=p.locator('.document-scope-nav select[name=scope]');
   assert(await filter.isVisible());
   assert(await p.locator('.document-area-nav a[aria-current]').isVisible());
   for(const scope of await filter.locator('option').evaluateAll(nodes=>nodes.map(el=>el.value).filter(Boolean))){
    targets.add(origin+'/vereinsverwaltung/?scope='+encodeURIComponent(scope)+'&view=documents');
   }
  }
  if(new URL(url).search==='?view=website'){
   const nav=p.locator('nav[aria-label="Website verwalten"]');
   assert(await nav.isVisible());
   assert(await nav.getByRole('link').count()>=7);
  }
  const pageFields=await p.locator('main input:not([type=hidden])').evaluateAll(nodes=>nodes
   .filter(el=>/^(?:page|[a-z_]+_page|[a-z_]+\[page\])$/.test(el.name)&&el.type!=='search')
   .map(el=>el.name));
  const row={route:new URL(url).search,status:res.status(),issues:[],pageFields};
  for(const width of [320,390,1280]){
   await p.setViewportSize({width,height:900});
   if(process.env.DVM_MENU_ARTIFACTS&&[390,1280].includes(width)&&['?view=documents','?view=website','?tab=languages&view=settings','?tab=roles&view=settings'].includes(row.route)){
    await p.screenshot({animations:'disabled',path:process.env.DVM_MENU_ARTIFACTS+'/'+(row.route.includes('documents')?'documents':row.route.includes('languages')?'languages':row.route.includes('roles')?'roles':'website')+'-'+width+'.png'});
   }
   const issues=await p.evaluate(()=>{
    const problems=[];
    if(document.documentElement.scrollWidth>innerWidth+2)problems.push('body');
    for(const n of document.querySelectorAll('main nav.module-tabs,main .language-tabs,main .finance-area-menu summary,main .manager-context')){
     if(n.closest('details.module-navigation:not([open]),details.website-area-menu:not([open]),details.finance-area-menu:not([open]),details.communication-area-menu:not([open])'))problems.push('hidden '+n.className);
     if(!n.getClientRects().length||n.closest('details:not([open])')&&!n.matches('summary'))continue;
     const name=n.className||n.tagName;
     if(n.scrollWidth>n.clientWidth+2||n.getBoundingClientRect().right>innerWidth+2)problems.push('overflow '+name);
     if([...n.querySelectorAll('a')].some(a=>a.offsetWidth&&a.offsetHeight<43))problems.push('small '+name);
     if(n.matches('nav.module-tabs')&&!n.querySelector('[aria-current],.active'))problems.push('no current '+name);
    }
    return problems;
   });
   if(issues.length)row.issues.push([width,...issues]);
  }
  results.push(row);
  console.log('MENU '+JSON.stringify(row));
 }
 console.log('MENU TOTAL '+JSON.stringify({pages:results.length,errors,failed:results.filter(x=>x.status>=400).length}));
 assert.deepEqual(errors,[]);
 assert.deepEqual(results.filter(x=>x.pageFields.length),[]);
 assert(!results.some(x=>x.status>=400));
 assert(results.some(x=>x.route==='?view=documents'));
 assert(results.some(x=>x.route==='?view=website'));
 assert(!results.some(x=>x.issues.some(([width,...issues])=>issues.includes('no current module-tabs section-sub-nav'))));
 assert(!results.some(x=>x.issues.some(([width,...issues])=>issues.some(v=>v.startsWith('hidden ')||v.startsWith('overflow ')||v.startsWith('small ')))));
}finally{await browser.close();}
