import {submitManagerLogin} from './support/submit-manager-login.mjs';
import fs from 'node:fs';
import {createHash} from 'node:crypto';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const f=JSON.parse(fs.readFileSync(process.argv[2]));
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});let checks=0;
const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};
async function go(page,url){const response=await page.goto(url,{waitUntil:'domcontentloaded'});if(response.status()!==200)console.error({url,status:response.status(),alerts:await page.locator('[role=alert]').allTextContents()});check(response.status()===200,'actual authenticated bank response');}
async function login(page,origin,role='admin'){await go(page,origin+'/login');await page.locator('[name=email]').fill(f.accounts[role].email);await page.locator('[name=password]').fill(f.password);await submitManagerLogin(page,page.getByRole('button',{name:'Anmelden und Vereinsmanager öffnen',exact:true}),origin,role,30000);}
async function layout(page,label){
 for(const width of [320,390,820])for(const size of [16,32]){
  await page.setViewportSize({width,height:1000});await page.evaluate(s=>document.documentElement.style.fontSize=s+'px',size);await page.evaluate(()=>document.fonts.ready);
  const probe=page.locator('.bank-import-workspace .muted').first();if(await probe.count())check(Math.abs(await probe.evaluate(e=>parseFloat(getComputedStyle(e).fontSize))-size*.875)<.1,label+' actual doubled text');
  await page.waitForFunction(()=>document.documentElement.scrollWidth<=innerWidth+1,null,{timeout:3000}).catch(async error=>{await page.screenshot({path:'/workspace/kulturhus-bank-import-overflow.png',fullPage:false});console.error(await page.evaluate(()=>[...document.querySelectorAll('body *')].filter(e=>e.getBoundingClientRect().right>innerWidth+1).slice(0,8).map(e=>({tag:e.tagName,cls:e.className,right:e.getBoundingClientRect().right}))));throw error;});
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),label+' fits '+width+'/'+size);
 }
 await page.evaluate(()=>document.documentElement.style.fontSize='16px');await page.setViewportSize({width:390,height:1000});
}
try{
 for(const [caseName,data] of Object.entries(f.data.cases)){
  const app=caseName.split('-')[0],js=caseName.endsWith('-js'),origin=f.origins[app];console.log('Bank import actual '+caseName);
  const context=await browser.newContext({javaScriptEnabled:js,viewport:{width:390,height:1000},hasTouch:true,acceptDownloads:true});let external=0;await context.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():(external++,route.abort()));
  const page=await context.newPage(),errors=[];page.on('pageerror',error=>errors.push(error.message));await login(page,origin);
  const cashScope={view:'finance',tab:'bank',account:f.data.cash_origin,from:'2024-01-01',to:'2024-12-31',cash_page:'2'};
  await go(page,origin+'/vereinsverwaltung/?'+new URLSearchParams(cashScope));
  await page.getByRole('link',{name:'Bankabrufe prüfen',exact:true}).press('Enter');
  const cashFilter=page.locator('[data-bank-import-filter]');
  await cashFilter.waitFor();
  check(await cashFilter.locator('[name=account]').inputValue()===''&&await page.locator('[data-bank-import-record]').count()>0,
    'cashbook entry shows open bank rows without an invisible cash filter');
  await cashFilter.locator('[name=account]').selectOption(f.data.bank);
  await cashFilter.getByRole('button',{name:'Bankzeilen suchen',exact:true}).press('Enter');
  await page.waitForURL(url=>url.searchParams.get('account')===f.data.bank);
  const back=page.getByRole('link',{name:'Zurück zu Bank und Kasse',exact:true});
  const bankList=new URL(page.url());
  await back.press('Enter');
  await page.locator('[data-cashbook-interface]').waitFor();
  check(await page.locator('[data-cashbook-filter] [name=cash_page]').inputValue()==='2','second cashbook page stays selected');
  const returned=new URL(page.url()).searchParams;
  check(Object.entries(cashScope).every(([k,v])=>returned.get(k)===v)&&![...returned.keys()].some(k=>k.startsWith('import_')),
    'cashbook return restores the original account and period after a bank filter change');
  if(caseName==='front-nojs'){
    for(const invalid of [f.data.foreign_cash,f.data.bank,'//invalid.example']){
      bankList.searchParams.set('import_cash',invalid);
      await go(page,bankList.href);
      const target=new URL(await back.getAttribute('href'),page.url());
      check(target.origin===origin&&target.searchParams.get('account')===f.data.bank&&!target.searchParams.has('import_cash'),
        'only a current cashbook of this club may override the bank return');
    }
  }
  const scope={view:'finance',tab:'bank',account:f.data.bank,bank_q:'Own original ledger scope 0',bank_page:'3'};
  await go(page,origin+'/vereinsverwaltung/?'+new URLSearchParams(scope));await page.getByRole('link',{name:'Bankabrufe prüfen',exact:true}).click();await page.locator('[data-bank-import-filter]').waitFor();
  await layout(page,'unfiltered original bank rows');let search=page.locator('[data-bank-import-filter]');await search.getByLabel('Status',{exact:true}).selectOption('');await search.getByRole('button',{name:'Bankzeilen suchen',exact:true}).click();await page.locator('[data-bank-import-list-state=""]').waitFor();
  const oldPager=page.locator('form').filter({has:page.locator('select[name=import_page]')}),lastPage=await oldPager.locator('select[name=import_page] option').last().getAttribute('value');check(Number(lastPage)>10,'actual complete original catalogue has more than two hundred rows');await oldPager.locator('[name=import_page]').selectOption(lastPage);await oldPager.getByRole('button',{name:'Seite anzeigen',exact:true}).click();await page.locator('[data-bank-import-list-page="'+lastPage+'"]').waitFor();await page.locator('[data-bank-import-record="'+f.data.old_record+'"]').waitFor();check(true,'actual last original page reaches the oldest bank row');
  search=page.locator('[data-bank-import-filter]');await search.getByLabel('Status',{exact:true}).selectOption('');await search.getByLabel('Bankzeile suchen',{exact:true}).fill('%');await search.getByRole('button',{name:'Bankzeilen suchen',exact:true}).click();await page.locator('[data-bank-import-list-search="%"][data-bank-import-list-page="1"]').waitFor();
  await page.locator('[data-bank-import-record="'+f.data.old_record+'"]').waitFor();check(await page.locator('[data-bank-import-record]').count()===1,'actual bank search reaches the oldest original beyond two hundred saved rows');await layout(page,'complete bank original list');
  search=page.locator('[data-bank-import-filter]');await search.getByLabel('Bankzeile suchen',{exact:true}).fill(data.tag);await search.getByRole('button',{name:'Bankzeilen suchen',exact:true}).click();await page.locator('[data-bank-import-record="'+data.existing+'"]').getByRole('link',{name:'Bankzeile prüfen',exact:true}).click();
  let form=page.locator('#bank-import-decision');const reason=caseName==='front-nojs'?'ä'.repeat(499)+'0':'Own reviewed existing '+caseName+' <em>0</em> ä🙂';await form.getByLabel('Was trifft zu?',{exact:true}).selectOption('existing');await form.getByLabel('Begründung',{exact:true}).fill(reason);
  await form.getByRole('combobox',{name:'Zahlungsseite',exact:true}).selectOption('7');await form.getByRole('button',{name:'Zahlungsseite anzeigen',exact:true}).click();await page.locator('[data-bank-import-candidate-page="7"]').waitFor();form=page.locator('#bank-import-decision');check(await form.getByLabel('Begründung',{exact:true}).inputValue()===reason&&await form.getByLabel('Was trifft zu?',{exact:true}).inputValue()==='existing','candidate pagination retains the complete review intention');
  await form.getByLabel('Vorhandene Zahlung suchen',{exact:true}).fill(data.existing_payment);await form.getByRole('button',{name:'Zahlungen suchen',exact:true}).click();await page.locator('[data-bank-import-candidate-search="'+data.existing_payment+'"][data-bank-import-candidate-page="1"]').waitFor();form=page.locator('#bank-import-decision');
  check(await page.locator('[data-bank-import-candidate]').count()===1,'actual payment search finds the intended original beyond one hundred and one candidates');check((await page.locator('[role=alert]:visible,.error:visible').allTextContents()).join('').trim()==='','read-only review actions are handled once without a second financial dispatcher');await form.locator('[name=choose_transaction][value="'+data.existing_payment+'"]').click();await page.locator('[data-bank-import-selected="'+data.existing_payment+'"]').waitFor();form=page.locator('#bank-import-decision');
  if(caseName==='front-nojs'){await form.getByRole('combobox',{name:'Originalseite',exact:true}).selectOption('2');await form.getByRole('button',{name:'Originalseite anzeigen',exact:true}).click();form=page.locator('#bank-import-decision');check(await form.getByLabel('Begründung',{exact:true}).inputValue()===reason&&await form.locator('[name=transaction]').inputValue()===data.existing_payment,'older original page preserves full reason and selected actual payment');}
  const original=page.locator('.bank-import-observation').first();await original.locator('summary').click();const originalLink=original.getByRole('link',{name:'Gespeichertes Bankoriginal herunterladen',exact:true});
  const downloadEvent=page.waitForEvent('download');await originalLink.click();const download=await downloadEvent;check(createHash('sha256').update(fs.readFileSync(await download.path())).digest('hex')===data.original_sha256,'actual private browser download has exact original bank JSON bytes');
  await form.locator('[name=record_version]').evaluate(e=>e.value='0');await form.getByRole('button',{name:'Geprüfte Entscheidung speichern',exact:true}).click();await page.getByText('Unveränderten ungeklärten Bankumsatz und Begründung prüfen.',{exact:true}).waitFor();form=page.locator('#bank-import-decision');
  check(await form.getByLabel('Begründung',{exact:true}).inputValue()===reason&&await form.locator('[name=record_version]').inputValue()==='0'&&await form.locator('[name=transaction]').inputValue()===data.existing_payment,'stale review keeps exact reason original version and selected source');await layout(page,'stale bank review');
  await form.getByRole('button',{name:'Aktuellen Bankstand prüfen',exact:true}).click();await page.getByText('Aktueller Bankstand neu gelesen. Auswahl und Grund bleiben erhalten. Die Entscheidung anschließend gesondert bestätigen.',{exact:true}).waitFor();form=page.locator('#bank-import-decision');
  check(await form.locator('[name=record_version]').inputValue()==='1'&&await form.getByLabel('Begründung',{exact:true}).inputValue()===reason,'explicit current read adopts current source without recording money');
  const replay=await form.evaluate(el=>Object.fromEntries(new FormData(el)));replay.review_commit='1';await form.getByRole('button',{name:'Geprüfte Entscheidung speichern',exact:true}).click();await page.getByText('Ursprüngliche Entscheidung zum Bankumsatz gespeichert. Den aktuellen Stand unten prüfen.',{exact:true}).waitFor();
  check(await page.getByRole('button',{name:'Geprüfte Entscheidung speichern',exact:true}).count()===0&&await page.getByText('Mit vorhandener Zahlung verbunden',{exact:true}).count()===1,'accepted decision becomes immutable readable history');await layout(page,'accepted original bank decision');
  if(caseName==='front-nojs'){const repeated=await context.request.post(page.url(),{headers:{Origin:origin,'User-Agent':await page.evaluate(()=>navigator.userAgent)},form:replay});check(repeated.status()===200&&(await repeated.text()).includes('Ursprüngliche Entscheidung zum Bankumsatz gespeichert.'),'real same original decision survives a repeated accepted HTTP request');await page.locator('.bank-import-history').scrollIntoViewIfNeeded();await page.screenshot({path:'/workspace/kulturhus-bank-import-review-mobile.png',fullPage:false});}
  await page.getByRole('link',{name:'Übernommenen Kontoumsatz öffnen',exact:true}).click();await page.getByRole('heading',{name:'Kontoumsatz zuordnen',exact:true}).waitFor();check(new URL(page.url()).searchParams.get('transaction')===data.existing_payment,'existing source opens its actual original financial movement');const creator=page.locator('details').filter({has:page.getByText('Kein passender Beleg? Neuen Beleg zu diesem Umsatz erfassen',{exact:true})});if(!await creator.evaluate(e=>e.open))await creator.locator('summary').click();await creator.getByRole('link',{name:'Einnahme',exact:true}).click();await page.locator('#finance-form').waitFor();check(new URL(page.url()).searchParams.get('import_record')===data.existing&&new URL(page.url()).searchParams.get('import_q')===data.tag,'actual new receipt retains its originating bank original and filters');await page.getByRole('link',{name:'Abbrechen',exact:true}).click();await page.getByRole('heading',{name:'Kontoumsatz zuordnen',exact:true}).waitFor();await page.getByRole('link',{name:'Zur Bankübernahmeprüfung',exact:true}).click();await page.locator('#bank-import-decision').waitFor();
  check(new URL(page.url()).searchParams.get('import_record')===data.existing&&new URL(page.url()).searchParams.get('import_q')===data.tag&&new URL(page.url()).searchParams.get('bank_q')===scope.bank_q,'actual financial source returns to its original review and all list filters');
  for(const kind of ['new','ignore','conflict']){
   await go(page,origin+'/vereinsverwaltung/?'+new URLSearchParams({...scope,bank_import:'1',import_state:'',import_q:data.tag,import_record:data[kind]}));form=page.locator('#bank-import-decision');
   const decision=kind==='conflict'?'keep':kind,explanation=caseName==='front-nojs'&&kind==='new'?'🙂'.repeat(499)+'0':'Own actual '+caseName+' '+kind+' 0';await form.getByLabel('Was trifft zu?',{exact:true}).selectOption(decision);await form.getByLabel('Begründung',{exact:true}).fill(explanation);
   if(kind==='new'){await form.getByRole('button',{name:'Geprüfte Entscheidung speichern',exact:true}).click();await page.getByText('Eine zusätzliche tatsächlich erfolgte Zahlung ausdrücklich bestätigen.',{exact:true}).waitFor();form=page.locator('#bank-import-decision');check(await form.getByLabel('Begründung',{exact:true}).inputValue()===explanation&&await form.getByLabel('Was trifft zu?',{exact:true}).inputValue()==='new','unconfirmed additional money is rejected while whole Unicode intention remains');await form.locator('[name=new_confirm]').check();}
   if(kind==='conflict'){check(await form.locator('[name=decision] option[value=new]').count()===0,'changed bank response cannot offer another money movement');const observation=page.locator('.bank-import-observation').first();await observation.locator('summary').click();check((await observation.innerText()).includes(data.changed_amount+',00 €'),'current differing bank amount remains separately readable');}
   await form.getByRole('button',{name:'Geprüfte Entscheidung speichern',exact:true}).click();await page.getByText('Ursprüngliche Entscheidung zum Bankumsatz gespeichert. Den aktuellen Stand unten prüfen.',{exact:true}).waitFor();check(await page.getByText(explanation,{exact:true}).count()===1,'full accepted decision reason remains in history');if(kind==='new')check(await page.getByRole('link',{name:'Übernommenen Kontoumsatz öffnen',exact:true}).count()===1,'actual additional payment exposes its recorded source');
  }
  check(external===0&&errors.length===0,'no external bank request or browser error');await context.close();
 }
 for(const app of ['front','direct'])for(const role of ['reader','foreign']){
  const origin=f.origins[app],context=await browser.newContext({javaScriptEnabled:false}),page=await context.newPage();await login(page,origin,role);const response=await page.goto(origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'finance',tab:'bank',bank_import:'1',import_record:Object.values(f.data.cases)[0].existing}),{waitUntil:'domcontentloaded'});
  check(response.status()===403&&await page.locator('#bank-import-decision').count()===0&&!(await page.locator('body').innerText()).includes('Own import front-'),'reader and foreign role cannot inspect private bank originals');await context.close();
 }
 console.log(JSON.stringify({suite:'bank-import-review-browser',checks,external_actions:0}));
}catch(error){for(const context of browser.contexts())for(const page of context.pages()){await page.screenshot({path:'/workspace/kulturhus-bank-import-review-failure.png',fullPage:false}).catch(()=>{});console.error(JSON.stringify({url:page.url(),headings:await page.locator('h1,h2').allTextContents(),alerts:await page.locator('[role=alert],.error').allTextContents(),body:(await page.locator('body').innerText()).slice(-2200)}));}throw error;}finally{await browser.close();}
