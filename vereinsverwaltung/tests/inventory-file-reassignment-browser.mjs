import {singleLanguageChange,waitForManagerPage} from './support/manager-login.mjs';
import fs from'node:fs';const f=JSON.parse(fs.readFileSync(0,'utf8')),{chromium}=await import(process.env.PLAYWRIGHT_MODULE),browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox']});let checks=0,external=0,posts=0,client=32;const views=[],errors=[],check=(ok,label)=>{if(!ok)throw Error(label);checks++;};try{for(const entry of['front','direct'])for(const js of[true,false]){const origin=f.origins[entry],c=await browser.newContext({javaScriptEnabled:js,serviceWorkers:'block',extraHTTPHeaders:{'X-Owned-Finance-Help-Client':String(++client)}});await c.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():(external++,r.abort()));
    // Only the explicit locale setup may post. Keep the recovery and target pages read-only.
    const languageChange=singleLanguageChange(origin,'en');
    let selectingLanguage=false,changes=0;
    c.on('request',r=>{
        if(r.method()!=='POST'||!new URL(r.url()).pathname.startsWith('/vereinsverwaltung/'))return;
        if(selectingLanguage&&languageChange(r))changes++;
        else posts++;
    });
    const p=await c.newPage();p.on('pageerror',e=>errors.push(e.message));await p.goto(origin+'/login',{waitUntil:'load'});await p.locator('[name=email]').fill(f.accounts.admin.email);await p.locator('[name=password]').fill(f.password);await Promise.all([p.waitForNavigation({waitUntil:'load'}),p.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).click()]);await waitForManagerPage(p);await p.goto(origin+'/account?section=language',{waitUntil:'load'});const language=p.locator('form:has([name=operation][value=select-language])');await language.locator('[name=interface_locale]').selectOption('en');
    selectingLanguage=true;
    await Promise.all([p.waitForNavigation({waitUntil:'load'}),language.getByRole('button').click()]);
    selectingLanguage=false;
    check(changes===1,'exactly one English language selection for '+entry+' js='+js);
    const d=f.data.reassignment,url=origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'inventory',tab:'items',item:d.item,file_request:d.request});const response=await p.goto(url,{waitUntil:'load'});check(response.status()===409,'actual later reassignment refuses stale receipt');check(await p.locator('[data-inventory-file-saved]').count()===0&&await p.locator('[data-inventory-file-form]').count()===0,'old receipt neither claims current attachment nor silently reattaches');const original=JSON.parse(await p.locator('[data-inventory-file-original] pre').innerText());check(original.query.item===d.item&&original.query.file_request===d.request,'original recovery address stays visible after later reassignment');check((await p.locator('main').innerText()).includes('The original file assignment has changed. Check the current document state.'),'actual reassignment message follows current personal language');await p.goto(origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'inventory',tab:'items',item:d.other}),{waitUntil:'load'});check(await p.locator('[data-inventory-file-id="'+d.document+'"]').count()===1,'actual current target shows the existing original file');views.push(entry+'-'+(js?'js':'nojs'));await c.close();}
check(external===0,'later assignment review issues no external request');
check(posts===0,'later assignment review issues no business POST');
check(errors.length===0,'later assignment review has no JavaScript errors');
console.log(JSON.stringify({suite:'inventory-file-reassignment-browser',checks,views,external_requests:external,financial_submissions:posts,javascript_errors:errors.length}));}finally{await browser.close();}
