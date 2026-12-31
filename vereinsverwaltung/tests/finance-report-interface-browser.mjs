import fs from 'node:fs';import crypto from 'node:crypto';
const fixture=JSON.parse(fs.readFileSync(0,'utf8'));const{chromium}=await import(process.env.PLAYWRIGHT_MODULE);const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});let checks=0,views=0,external=0,stage='start';const errors=[],completed=[],downloads=[],journalDownloads=[],keyboards=[];
const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};const go=(p,url)=>p.goto(url,{waitUntil:'domcontentloaded'});
async function login(p,origin,role,locale){await go(p,origin+'/login');await p.locator('[name=email]').fill(fixture.accounts[role].email);await p.locator('[name=password]').fill(fixture.password);await Promise.all([
 p.waitForURL(u=>u.origin===origin&&u.pathname==='/vereinsverwaltung/',{waitUntil:'domcontentloaded'}),
 p.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).click()
]);await go(p,origin+'/account?section=language');const f=p.locator('form:has([name=operation][value=select-language])');await f.locator('[name=interface_locale]').selectOption(locale);await Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}),f.getByRole('button').click()]);}
async function context(profile,role,index,origin){const offset={admin:0,finance:8,reader:16,foreign:24,general:32}[role];const c=await browser.newContext({javaScriptEnabled:profile.js,hasTouch:true,isMobile:true,viewport:{width:390,height:1000},serviceWorkers:'block',extraHTTPHeaders:{'X-Owned-Finance-Help-Client':String(index+offset)}});await c.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():(external++,r.abort()));return c;}
async function checkJournalColumns(page, stage) {
    const table = page.locator('.report-journal');
    const open = page.locator('[data-report-columns-open]');
    const dialog = page.locator('#report-columns-dialog');
    const option = key => dialog.locator('[data-report-column-option="' + key + '"]');
    const save = dialog.locator('[data-report-columns-save]');
    const columns = async mask => table.evaluate((t, expected) => {
        const rows = [t.tHead.rows[0], ...t.querySelectorAll('[data-report-row]')];
        return rows.every(row => Array.from(row.cells, cell => cell.hidden ? '0' : '1').join('') === expected)
            && [...t.querySelectorAll('.report-empty')].every(c => c.colSpan === expected.replaceAll('0','').length);
    }, mask);
    check(await columns('111111110'), 'journal starts with tags hidden '+stage);
    await open.press('Enter');
    for (const key of ['date', 'amount']) {
        check(await option(key).isDisabled() && await option(key).isChecked(), 'required journal column '+key+' '+stage);
    }
    await option('tags').check();
    await dialog.locator('footer [data-report-columns-cancel]').click();
    check(await columns('111111110') && !await option('tags').isChecked(), 'cancel discards column edits '+stage);
    await open.press('Enter');
    await option('info').uncheck();
    await page.keyboard.press('Escape');
    await dialog.waitFor({state:'hidden'});
    check(await columns('111111110') && await option('info').isChecked(), 'escape discards column edits '+stage);
    await open.press('Enter');
    await option('info').uncheck();
    await option('tags').check();
    await save.press('Enter');
    check(await columns('011111111') && await table.locator('.report-info').first().isHidden(), 'swap columns of equal count '+stage);
    await open.press('Enter');
    await save.press('Enter');
    check(await columns('011111111'), 'unchanged save preserves the full table '+stage);
    await open.press('Enter');
    await option('info').check();
    await option('tags').uncheck();
    await save.press('Enter');
    check(await columns('111111110') && await table.locator('.report-info').first().isVisible()
        && await table.locator('tr.is-selected').count() === 1, 'restore info and keep row selection '+stage);
}
async function checkJournalSelection(page, stage) {
    const table = page.locator('.report-journal');
    const rows = table.locator('[data-report-row]');
    const first = rows.first(), second = rows.nth(1);
    const info = first.locator('.report-info');
    const selected = table.locator('tr.is-selected');
    const only = async row => (await selected.count()) === 1 && await row.evaluate(r => r.classList.contains('is-selected'));
    await first.locator('td:nth-child(2)').click();
    check(await only(first) && await first.evaluate(r => getComputedStyle(r).boxShadow !== 'none'), 'visible cell selection '+stage);
    await second.press('Space');
    check(await only(second), 'Space selects the focused row '+stage);
    await first.focus();
    await page.keyboard.press('Tab');
    check(await info.evaluate(n => n === document.activeElement && !!n.getAttribute('aria-label')), 'keyboard reaches journal information '+stage);
    await page.keyboard.press('Enter');
    await page.keyboard.press('Space');
    check(await only(second), 'keys on information leave selection unchanged '+stage);
    await info.click();
    check(await only(first), 'information click selects its row '+stage);
    await second.press('Enter');
    check(await only(second), 'Enter switches rows '+stage);
    await second.press('Enter');
    check(await only(second), 'same row remains selected '+stage);
    await page.locator('[data-report-search-toggle]').click();
    const search = page.locator('[data-report-search]');
    await search.fill((await second.locator('td:nth-child(2)').innerText()).trim());
    await search.press('Enter');
    check(await only(second) && await second.isVisible(), 'matching row remains selected '+stage);
    await search.fill('Own absent selection');
    await search.press('Enter');
    check(await selected.count() === 0 && await second.isHidden(), 'search clears a hidden selection '+stage);
    await page.locator('[data-report-search-clear]').click();
    check(await selected.count() === 0 && await second.isVisible(), 'reset does not resurrect a selection '+stage);
    await second.press('Space');
    check(await only(second), 'cleared row can be selected again '+stage);
    await page.locator('[data-report-search-toggle]').click();
}
async function fit(p,label,selector){for(const width of[320,390,820])for(const size of[16,32]){await p.setViewportSize({width,height:1000});await p.evaluate(size=>document.documentElement.style.fontSize=size+'px',size);await p.waitForFunction(()=>document.documentElement.scrollWidth<=innerWidth+1,null,{timeout:1000}).catch(()=>{});check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),label+' fits '+width+'/'+size);check(await p.locator(selector).first().evaluate((n,size)=>parseFloat(getComputedStyle(n).fontSize)>=size-.1,size),label+' text scales '+width+'/'+size);if(await p.locator('svg.report-chart').count()){const shape=await p.locator('svg.report-chart').evaluate(n=>({actual:n.getBoundingClientRect().width,declared:Number(n.getAttribute('width'))}));if(Math.abs(shape.actual-shape.declared*size/16)>=2)console.log(JSON.stringify({event:'report-chart-scale',label,width,size,shape,expected:shape.declared*size/16}));check(Math.abs(shape.actual-shape.declared*size/16)<2,label+' scales the complete diagram and its labels '+width+'/'+size);}const short=await p.locator(':is(.finance-reports,.finance-report-errors) :is(button,a,summary,input:not([type=hidden]):not([type=checkbox]):not([type=radio]),select,[tabindex="0"])').evaluateAll(nodes=>nodes.filter(n=>n.getClientRects().length&&n.getBoundingClientRect().height<43.5).map(n=>({tag:n.tagName,name:n.name||'',text:(n.textContent||'').slice(0,120),height:n.getBoundingClientRect().height})));if(short.length)console.log(JSON.stringify({event:'short-report-controls',stage,label,width,size,controls:short}));check(short.length===0,label+' keeps44px controls');views++;}await p.evaluate(()=>document.documentElement.style.fontSize='16px');await p.setViewportSize({width:390,height:1000});}
async function repair(p,button,keyboard=false){const nonce=crypto.randomBytes(8).toString('hex');await button.locator('xpath=ancestor::form').evaluate((n,v)=>n.dataset.ownReportRepair=v,nonce);const request=p.waitForRequest(r=>r.method()==='GET'&&new URL(r.url()).searchParams.get('tab')==='reports'),response=p.waitForResponse(r=>r.request().method()==='GET'&&new URL(r.url()).searchParams.get('tab')==='reports');let loaded;const ready=new Promise(resolve=>loaded=resolve);p.once('domcontentloaded',loaded);const[,sent]=await Promise.all([keyboard?button.press('Enter'):button.click(),request,response]);if(sent.isNavigationRequest())await ready;else{p.off('domcontentloaded',loaded);await p.waitForFunction(v=>!document.querySelector('[data-own-report-repair="'+v+'"]'),nonce);}p.off('domcontentloaded',loaded);}
try{let index=0;for(const profile of fixture.data.profiles){index++;const origin=fixture.origins[profile.app],base=origin+'/vereinsverwaltung/?view=finance&tab=reports&from=2026-01-01&to=2026-02-28&account='+fixture.data.account,en=profile.locale==='en',t=(de,eng)=>en?eng:de;stage=profile.tag;console.log('Reports '+stage);const c=await context(profile,'admin',index,origin);const p=await c.newPage();p.setDefaultTimeout(20000);p.on('pageerror',e=>errors.push(e.message));try{
await login(p,origin,'admin',profile.locale);
if (profile.locale==='de') {
 const reportUrl=origin+'/vereinsverwaltung/?view=finance&tab=reports&treasury=1&year=2026';
 const loaded=await go(p,reportUrl);
 check(loaded.status()===200&&await p.locator('.treasury .tr-lead').count()===1,'treasurer annual page '+stage+' '+loaded.status());
 check((await p.locator('.treasury .tr-lead').innerText()).includes('31,00'),'annual actual result '+stage);
 check(await p.locator('.treasury [data-balance]').count()>=1,'real accounts to compare '+stage);
 if(profile.js){
   const balance=p.locator('.treasury [data-balance]').first();
   await balance.fill('0,01');
   await p.locator('.treasury output[data-error]').first().waitFor({timeout:4000});
 }
 check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'annual phone width '+stage);
 const show=await p.locator('.treasury [href*="treasury_file=show"]').getAttribute('href');
 await go(p,new URL(show,reportUrl).href);
 check(await p.locator('[data-slide]').count()>5&&!(await p.locator('body').innerText()).includes('Own literal'),'projection hides bank labels '+stage);
 if(profile.js){
   const viewport=p.viewportSize();
   await p.setViewportSize({width:320,height:850});
   await p.evaluate(()=>document.documentElement.style.fontSize='32px');
   const region=p.locator('[data-slide]').first().locator('.tr-scroll').first();
   await region.focus();
   check(await region.evaluate(el=>el.scrollWidth>el.clientWidth),'projector has columns off screen '+stage);
   await p.keyboard.press('ArrowRight');
   await p.waitForFunction(()=>document.activeElement.matches('.tr-scroll')&&document.activeElement.scrollLeft>0,null,{timeout:4000});
   check(await p.locator('[data-slide]').first().isVisible(),'table arrow retains the slide '+stage);
   await p.evaluate(()=>document.documentElement.style.removeProperty('font-size'));
   await p.setViewportSize(viewport);
   await p.locator('[data-next]').click();
   check(await p.locator('[data-slide]').nth(1).isVisible(),'projector navigation '+stage);
 }
}
if(!profile.js){const fallbackStyle=await c.request.get(origin+'/vereinsverwaltung/finance-reports-nojs.css');check(fallbackStyle.ok()&&(await fallbackStyle.body()).equals(fs.readFileSync(new URL('../public/finance-reports-nojs.css',import.meta.url))),'actual no-script report stylesheet is served byte exactly '+stage);}const response=await go(p,base);check(response.status()===200&&await p.locator('[data-finance-reports]').count()===1,'actual report workspace '+stage);check((await p.locator('.finance-reports').innerText()).includes(t('Januar 2026','January 2026'))&&(await p.locator('.report-resultbar').innerText()).includes('+21,00 €'),'actual locale and original amounts '+stage);check((await p.locator('.finance-reports').innerText()).includes('Own literal Einnahmen & Ausgaben account'),'human original name remains literal '+stage);await fit(p,'actual report '+stage,'.report-resultbar span');
if(profile.js){const reopen=p.locator('.report-filter-reopen');check(await reopen.isVisible(),'actual mobile filter entry is discoverable '+stage);await reopen.click();await p.locator('.report-filter').waitFor({state:'visible'});check(await p.locator('[data-report-print]').isVisible(),'actual JavaScript print entry remains available '+stage);}else check(await p.locator('.report-filter').isVisible()&&!(await p.locator('[data-report-print]').isVisible()),'actual no-script filters are directly usable without a dead print action '+stage);
await p.locator('#finance-report-filters [name=to]').fill('2026-03-31');await repair(p,p.locator('.report-create'));check(new URL(p.url()).searchParams.get('to')==='2026-03-31'&&new URL(p.url()).searchParams.get('account')===fixture.data.account&&(await p.locator('.report-resultbar').innerText()).includes('+21,00 €'),'actual normal filter controls create the requested period and preserve exact scope '+stage);await go(p,base);

const exportUrl=new URL(await p.locator('a[href*="download=finance-report-xlsx"]').getAttribute('href'),origin);check(exportUrl.origin===origin&&exportUrl.searchParams.get('account')===fixture.data.account&&exportUrl.searchParams.get('from')==='2026-01-01','export retains exact visible scope '+stage);const exported=await c.request.get(exportUrl.href);const bytes=await exported.body();check(exported.status()===200&&bytes.subarray(0,2).toString()==='PK','actual original scoped XLSX '+stage);check(exported.headers()['x-owned-export-session']==='released','XLSX releases the PHP session before transfer '+stage);
const exportName='report-'+profile.tag+'.xlsx';fs.writeFileSync(fixture.root+'/'+exportName,bytes);downloads.push(exportName);for(const rejected of ['&report_type[whole]=Own%20unsupported%20report','&report_display=Own%20unsupported%20display','&account[whole]=Own%20unsupported%20account']){const refused=await c.request.get(base+'&download=finance-report-xlsx'+rejected);check(refused.status()>=400&&refused.status()<500&&(await refused.body()).subarray(0,2).toString()!=='PK','direct export rejects complete unsupported original filters '+stage);}

await go(p,base+'&from='+encodeURIComponent('Own complete invalid original date'));check(await p.locator('[data-report-repair]').count()===1&&await p.locator('[data-finance-reports]').count()===0&&await p.locator('[data-report-repair] [name=from]').inputValue()==='Own complete invalid original date','invalid original date retains full correction form '+stage);await fit(p,'retained report '+stage,'[data-report-repair] label');await p.locator('[data-report-repair] [name=from]').fill('2026-01-01');await repair(p,p.locator('[data-report-repair] button'));check(await p.locator('[data-finance-reports]').count()===1&&new URL(p.url()).searchParams.get('account')===fixture.data.account,'explicit repair preserves original account and period '+stage);
await go(p,base+'&report_display='+encodeURIComponent('Own unsupported original display'));check(await p.locator('[data-report-repair] [name=report_display]').inputValue()==='Own unsupported original display'&&await p.locator('a[href*="download=finance-report-xlsx"]').count()===0,'unknown display never becomes a table or export '+stage);await p.locator('[data-report-repair] [name=report_display]').selectOption('table');if(['front-js-de','direct-nojs-en'].includes(profile.tag)){await p.locator('[data-report-repair] button').focus();await repair(p,p.locator('[data-report-repair] button'),true);keyboards.push(profile.tag);}else await repair(p,p.locator('[data-report-repair] button'));check(await p.locator('[data-finance-reports]').count()===1,'selected display can be confirmed '+stage);
await go(p,base+'&from[whole]=Own%20whole%20unsupported%20date&account[whole]=Own%20whole%20unsupported%20account');check((await p.locator('[data-report-unsupported]').inputValue()).includes('Own whole unsupported date')&&(await p.locator('[data-report-unsupported]').inputValue()).includes('Own whole unsupported account')&&await p.locator('[data-report-repair] button').isDisabled(),'unsupported shapes require explicit new filters '+stage);
await go(p,base+'&report_display=chart&compare=1');check(await p.locator('.report-chart').count()===1&&!(await p.locator('.finance-reports').innerText()).includes('NaN'),'actual comparison chart has finite results '+stage);await fit(p,'actual chart '+stage,'.report-chart-heading h2');if(profile.tag==='front-js-en')await p.screenshot({path:'/workspace/kulturhus-gen64-report-chart.png',fullPage:true});
await go(p,base+'&report_type=journal');check((await p.locator('.report-journal').innerText()).includes('Own literal Einnahmen & Ausgaben account'),'actual journal keeps human original account names '+stage);await fit(p,'actual journal '+stage,'.report-resultbar span');check((await p.locator('[data-report-bank-coding]').innerText()).includes(t('aktuellen Kontoeinstellungen','current account settings')),'current bank provenance is explicit in personal language '+stage);const bankRows=await p.locator('.report-journal [data-report-row]').evaluateAll(rows=>rows.map(r=>({amount:r.cells[3].textContent,debit:r.cells[4].textContent,credit:r.cells[6].textContent,info:r.querySelector('.report-info')?.getAttribute('aria-label')})));check(bankRows.length===2&&bankRows.every(r=>(r.amount.includes('−')?r.credit:r.debit)==='18000'&&r.info.includes(t('Kein ursprünglicher Buchungsnachweis','Not an original posting record'))&&!r.info.includes(t('SKR-Kontonummer des Geldkontos fehlt','Cash or bank account SKR number missing'))),'actual journal places current code on money side with translated honest diagnostics '+stage);
if(profile.js) { await checkJournalSelection(p,stage); await checkJournalColumns(p,stage); }
const journalUrl=new URL(await p.locator('a[href*="download=finance-report-xlsx"]').getAttribute('href'),origin);check(journalUrl.searchParams.get('report_type')==='journal'&&journalUrl.searchParams.get('account')===fixture.data.account,'journal export preserves actual scoped report type '+stage);const journalResponse=await c.request.get(journalUrl.href),journalBytes=await journalResponse.body();check(journalResponse.status()===200&&journalBytes.subarray(0,2).toString()==='PK','actual journal XLSX download '+stage);const journalName='report-journal-'+profile.tag+'.xlsx';fs.writeFileSync(fixture.root+'/'+journalName,journalBytes);journalDownloads.push(journalName);if(profile.js){await p.locator('[data-report-search-toggle]').click();await p.locator('[data-report-search]').fill('Own impossible report row');await p.locator('[data-report-search-apply]').click();check((await p.locator('[data-report-search-status]').innerText()).includes(t('0 von','0 of')),'interactive search status follows locale '+stage);}completed.push(profile.tag);
}finally{await c.close();}
for(const role of['finance','reader','foreign','general']){const rc=await context(profile,role,index,origin);const rp=await rc.newPage();rp.setDefaultTimeout(20000);try{await login(rp,origin,role,profile.locale);await go(rp,base);if(['finance','reader'].includes(role))check(await rp.locator('[data-finance-reports]').count()===1&&(await rp.locator('.report-resultbar').innerText()).includes('+21,00 €'),'actual finance authority '+role+' '+stage);else check(await rp.locator('[data-finance-reports]').count()===0&&!(await rp.locator('body').innerText()).includes('Own literal Einnahmen & Ausgaben account'),'actual report scope excludes '+role+' '+stage);}finally{await rc.close();}}
}check(external===0&&errors.length===0,'complete report flow has no external requests or JavaScript errors');const result={profiles:completed,downloads,journal_downloads:journalDownloads,keyboards};fs.writeFileSync(fixture.root+'/finance-report-results.json',JSON.stringify(result));console.log(JSON.stringify({suite:'finance-report-interface-browser',checks,views,profiles:completed.length,actual_keyboard_profiles:keyboards,actual_exports:downloads.length,actual_journal_exports:journalDownloads.length,external_requests:external,javascript_errors:errors}));
}catch(error){console.error(JSON.stringify({stage,checks,views,error:error.stack}));throw error;}finally{await browser.close();}
