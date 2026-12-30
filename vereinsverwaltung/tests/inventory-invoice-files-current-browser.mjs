import {singleLanguageChange} from './support/manager-login.mjs';
import fs from'node:fs';const f=JSON.parse(fs.readFileSync(0,'utf8')),mode=process.argv[2];if(!['current','moved'].includes(mode))throw Error('Owned current original mode required');const{chromium}=await import(process.env.PLAYWRIGHT_MODULE),b=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});let checks=0,external=0,posts=0;const errors=[],check=(v,s)=>{if(!v)throw Error(mode+': '+s);checks++;};
// The fixture accepts clients 1..64. The upload cases use 1..33.
// Reuse each profile's client number for its metadata and link checks.
// Both modes still log in again with an independent browser context.
try{for(const[index,record]of f.data.current_requests.entries()){const[entry,js,locale,role]=record.tag.split('-'),origin=f.origins[entry],en=locale==='en',c=await b.newContext({javaScriptEnabled:js==='js',serviceWorkers:'block',viewport:{width:390,height:1100},extraHTTPHeaders:{'X-Owned-Finance-Help-Client':String(index+41)}});await c.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():(external++,r.abort()));
    // Only the explicit locale selection may submit before reading the original.
    const languageChange=singleLanguageChange(origin,locale);
    let selectingLanguage=false,changes=0;
    c.on('request',r=>{
        if(r.method()!=='POST'||!new URL(r.url()).pathname.startsWith('/vereinsverwaltung/'))return;
        if(selectingLanguage&&languageChange(r))changes++;
        else posts++;
    });
    const p=await c.newPage();p.on('pageerror',e=>errors.push(e.message));await p.goto(origin+'/login',{waitUntil:'domcontentloaded'});await p.locator('[name=email]').fill(f.accounts[role].email);await p.locator('[name=password]').fill(f.password);await Promise.all([p.waitForURL(u=>u.pathname==='/vereinsverwaltung/',{waitUntil:'domcontentloaded'}),p.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).click()]);await p.goto(origin+'/account?section=language',{waitUntil:'domcontentloaded'});const language=p.locator('form:has([name=operation][value=select-language])');await language.locator('[name=interface_locale]').selectOption(locale);
    selectingLanguage=true;
    await Promise.all([p.waitForResponse(r=>r.request().method()==='POST'),language.getByRole('button').click()]);
    selectingLanguage=false;
    check(changes===1,'exactly one language selection for '+record.tag);
    await p.waitForFunction(l=>document.documentElement.lang.startsWith(l),locale);const response=await p.goto(record.url,{waitUntil:'domcontentloaded'});check(response.status()===(mode==='current'?200:409),'actual original private request responds with its current assignment status');
if(mode==='current'){const saved=p.locator('[data-inventory-invoice-recorded]');await saved.waitFor({state:'attached'});check((await saved.innerText()).includes((en?'Current document title: ':'Heutiger Dokumenttitel: ')+record.later_title),'saved original request labels actual later current title honestly');check((await saved.innerText()).includes((en?'Current document date: ':'Heutiges Dokumentdatum: ')+'24.10.2026'),'saved original request labels actual later current date honestly');check(await p.locator('[data-inventory-invoice-form]').count()===0,'reading original after later metadata change offers no replacement upload');}
else{const original=p.locator('[data-inventory-invoice-original]');await original.waitFor({state:'attached'});check(await p.locator('[data-inventory-invoice-recorded]').count()===0&&await p.locator('[data-inventory-invoice-form]').count()===0,'changed current assignment cannot look like an accepted original or offer a new upload');const raw=JSON.parse(await original.locator('pre').textContent());check(raw.query.invoice_request===record.key&&raw.query.item===record.item,'whole original address remains available after actual later link change');await Promise.all([p.waitForURL(u=>u.searchParams.get('item')===record.item&&u.searchParams.has('invoice_recheck')&&!u.searchParams.has('invoice_request'),{waitUntil:'domcontentloaded'}),original.getByRole('link',{name:en?'Recheck item and invoice files':'Gegenstand und Rechnungsdateien neu prüfen',exact:true}).click({noWaitAfter:true})]);await p.locator('[data-inventory-invoice-form]').waitFor({state:'attached'});check(new URL(p.url()).searchParams.get('item')===record.item&&await p.locator('[data-inventory-invoice-form] [name=inventory_invoice_item]').inputValue()===record.item,'explicit recovery returns only to original own item without reattaching any old file');}
await c.close();}
check(posts===0,'reading the original issued '+posts+' unexpected manager submissions');
check(external===0,'no external requests while reading the original');
check(errors.length===0,'no browser errors '+JSON.stringify(errors));
console.log(JSON.stringify({suite:'inventory-invoice-files-current-browser',mode,checks,profiles:f.data.current_requests.length,manager_posts:posts,external_requests:external,javascript_errors:errors.length}));}finally{await b.close();}
