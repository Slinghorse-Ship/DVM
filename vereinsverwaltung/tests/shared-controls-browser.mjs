import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(0,'utf8'));
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,views=0,external=0;const errors=[];const check=(ok,label)=>{if(!ok)throw Error(label);checks++;console.log('PASS '+label);};
async function signIn(page,origin,role){await page.goto(origin+'/login');await page.locator('[name=email]').fill(f.accounts[role].email);await page.locator('[name=password]').fill(f.password);await Promise.all([page.waitForURL(u=>u.pathname==='/vereinsverwaltung/'),page.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).click()]);}
async function language(page,origin,code){await page.goto(origin+'/account?section=language#account-language');const form=page.locator('form:has([name=operation][value=select-language])');await form.locator('[name=interface_locale]').selectOption(code);await Promise.all([page.waitForNavigation(),form.getByRole('button').click()]);}
async function context(origin,js){const ctx=await browser.newContext({viewport:{width:390,height:1000},javaScriptEnabled:js,hasTouch:true,serviceWorkers:'block'});await ctx.route('**/*',r=>{if(new URL(r.request().url()).origin===origin)return r.continue();external++;return r.abort();});return ctx;}
try{
 for(const [app,js]of[['front',true],['direct',false]])for(const locale of['de','en']){
  const origin=f.origins[app],ctx=await context(origin,js),page=await ctx.newPage(),en=locale==='en',label=app+' '+locale;page.setDefaultTimeout(45000);page.on('pageerror',e=>{errors.push(e.message);console.log('PAGE ERROR '+e.message);});const t=(de,eng)=>en?eng:de;
  await signIn(page,origin,'admin');await language(page,origin,locale);await page.goto(origin+'/vereinsverwaltung/?view=free');const list=page.locator('.free-sidebar [data-simple-list]');await list.waitFor();
  if(js){
   await page.locator('.free-workspace[data-free-ready]').waitFor();const tools=page.locator('.free-sidebar .simple-list-tools'),nav=page.locator('.free-sidebar .simple-list-pages');
   check((await tools.locator('[role=status]').innerText()).includes(t('23 Einträge','23 entries'))&&(await nav.locator('span').innerText())===t('Seite 1 von 3','Page 1 of 3'),'real shared list counter and pagination use '+label);
   await nav.getByRole('button',{name:t('Weiter','Next'),exact:true}).click();check((await nav.locator('span').innerText())===t('Seite 2 von 3','Page 2 of 3'),'real next-page control uses '+label);
   await tools.getByRole('searchbox').fill('Zurück');check((await tools.locator('[role=status]').innerText())===t('1 Eintrag gefunden','1 entry found')&&await list.getByRole('link',{name:'Zurück',exact:true}).count()===1,'matching original row names are retained while only the counter translates '+label);
   await tools.getByRole('searchbox').fill('nonexistent-own-value');check((await tools.locator('[role=status]').innerText())===t('Keine passenden Einträge. Suche ändern oder leeren.','No matching entries. Change or clear the search.'),'real empty list guidance uses '+label);
   await tools.getByRole('searchbox').fill('');
   check(await page.evaluate(()=>window.KulturhusInterface.format('{label} – Seiten',{label:'Eigenes {page} <&>🙂'}))===t('Eigenes {page} <&>🙂 – Seiten','Eigenes {page} <&>🙂 – pages'),'formatting never reinterprets placeholders inside original values '+label);
  }else check(await list.getByRole('link').count()===23&&await page.locator('.simple-list-tools').count()===0,'all authorized original rows remain available without JavaScript '+label);
  for(const width of[320,390,820])for(const scale of[100,200]){await page.setViewportSize({width,height:1000});await page.evaluate(n=>document.documentElement.style.fontSize=n+'%',scale);views++;check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'shared list controls fit text and touch '+label+' '+width+' '+scale);}
  await page.setViewportSize({width:390,height:1000});await page.evaluate(()=>document.documentElement.style.fontSize='100%');await page.goto(origin+'/vereinsverwaltung/?view=inventory&tab=locations&new_location=1');
  // Location recovery uses a native selector, including when JavaScript is enabled.
  const holder=page.locator('select[name="data[holder_id]"]');
  await holder.waitFor();
  check(await holder.evaluate(el=>el.hasAttribute('data-select-native')&&el.options.length===131&&!el.parentElement.querySelector('[data-select-search-input]')),'location holder keeps its native contact choices '+label);
  await holder.selectOption(f.data.last_contact);
  check(await holder.evaluate(el=>new FormData(el.form).get(el.name))===f.data.last_contact,'location form retains the selected original holder '+label);
  // The loan catalogue uses the shared search control with the same contact set.
  await page.goto(origin+'/vereinsverwaltung/?view=inventory&tab=loans');
  const select=page.locator('#inventory-loan-catalogue select[name=borrower]');
  await select.waitFor({state:'attached'});
  check(await select.evaluate(el=>el.hasAttribute('data-iv-searchable')&&el.options.length===131),'loan filter offers the complete contact selection '+label);
  if(js){
   const input=select.locator('xpath=preceding-sibling::input[@data-select-search-input]');await input.waitFor();await input.click();const popup=page.locator('.select-search-popup:visible');await popup.waitFor();check(await popup.getByRole('option').count()===100&&(await popup.getByRole('status').innerText()).includes(t('Die ersten 100 von 131','Showing the first 100 of 131')),'real private contact picker bounds results with localized guidance '+label);
   await input.fill('129');await input.press('Enter');check(await select.inputValue()===f.data.last_contact&&(await input.inputValue()).includes(f.data.last_name),'keyboard choice retains the exact authorized original contact '+label);
   await input.click();await input.fill('nonexistent-own-value');check((await popup.getByRole('status').innerText())===t('Keine passenden Einträge. Suchtext ändern.','No matching entries. Change the search text.'),'real picker no-match guidance uses '+label);await input.press('Tab');check(await select.inputValue()===f.data.last_contact&&(await input.inputValue()).includes(f.data.last_name),'unsuccessful search cannot replace the previously confirmed original '+label);
   await input.tap();await input.fill('128');await popup.getByRole('option').first().tap();check(await select.inputValue()===f.data.other_contact,'real touch selection changes only the submitted identifier '+label);
   for(const width of[320,390,820])for(const scale of[100,200]){
    await page.setViewportSize({width,height:1000});
    await page.evaluate(n=>document.documentElement.style.fontSize=n+'%',scale);views++;
    // Scroll to the field after reflow, then complete a real selection at each size.
    await input.evaluate(el=>el.scrollIntoView({block:'center',behavior:'instant'}));
    const size=label+' '+width+' '+scale;
    await input.tap();await input.fill('129');
    const rect=await popup.boundingBox();
    check(rect.x>=-1&&rect.x+rect.width<=width+1,'real picker stays inside the touch viewport '+size);
    const option=popup.getByRole('option').first();
    check(await option.evaluate(el=>el.getBoundingClientRect().height>=43.9),'real picker retains touch-sized choices '+size);
    await option.tap();check(await select.inputValue()===f.data.last_contact,'real touch correction resumes the exact original selection '+size);
    if(width!==820||scale!==200){
     await input.tap();await input.fill('128');await option.tap();
     check(await select.inputValue()===f.data.other_contact,'touch selection switches to the other contact '+size);
    }
   }
  }else await select.selectOption(f.data.last_contact);
  check(await select.evaluate(el=>new FormData(el.form).get(el.name))===f.data.last_contact,'actual native form data retains the selected original identifier '+label);
  await ctx.close();
 }
 const origin=f.origins.front,ctx=await context(origin,true),page=await ctx.newPage();await signIn(page,origin,'reader');await language(page,origin,'en');await page.goto(origin+'/vereinsverwaltung/?view=free');await page.locator('.free-workspace[data-free-ready]').waitFor();check(await page.locator('.free-sidebar [data-simple-list] a').count()===1&&(await page.locator('.free-sidebar .simple-list-status').innerText())==='1 entry','real read-only identity counts only its authorized original list');await ctx.close();
 check(errors.length===0,'actual shared controls produce no application JavaScript error');check(external===0,'actual shared controls make no external request');console.log(JSON.stringify({suite:'shared-controls-browser',checks,views,external_actions:0}));
}catch(error){for(const ctx of browser.contexts())for(const page of ctx.pages())try{console.log('FAILED STATE '+JSON.stringify({url:page.url(),alerts:await page.getByRole('alert').allTextContents()}));}catch{}throw error;}finally{await browser.close();}
