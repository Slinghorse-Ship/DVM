import fs from 'node:fs';
import crypto from 'node:crypto';
const fixture=JSON.parse(fs.readFileSync(0,'utf8'));
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});
let checks=0,views=0,external=0,activeJs=false,stage='start',activePage=null;const errors=[],accepted={};
const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};
const go=(page,url)=>page.goto(url,{waitUntil:'domcontentloaded'});
const bank=(origin,query={})=>origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'finance',tab:'bank',...query});
async function login(page,origin,role,locale){
 await go(page,origin+'/login');await page.locator('[name=email]').fill(fixture.accounts[role].email);await page.locator('[name=password]').fill(fixture.password);
 await Promise.all([
  page.waitForResponse(r=>r.request().method()==='POST'&&new URLSearchParams(r.request().postData()||'').get('operation')==='login'),
  page.waitForURL(u=>u.origin===origin&&!/^\/login\/?$/.test(u.pathname),{waitUntil:'domcontentloaded'}),
  page.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).press('Enter')
 ]);
 await page.locator('main').first().waitFor({state:'attached'});
 check(await page.locator('form [name=operation][value=login]').count()===0,'signed in after the login navigation');
 await go(page,origin+'/account?section=language');const form=page.locator('form:has([name=operation][value=select-language])');await form.locator('[name=interface_locale]').selectOption(locale);await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button').click()]);
}
async function fit(page,label){
 for(const width of [320,390,820])for(const size of [16,32]){
  await page.setViewportSize({width,height:1000});await page.evaluate(value=>document.documentElement.style.fontSize=value+'px',size);
  await page.waitForFunction(()=>document.documentElement.scrollWidth<=innerWidth+1,null,{timeout:3000}).catch(()=>{});
  const overflow=await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1);
  if(overflow)console.error(await page.evaluate(()=>[...document.querySelectorAll('body *')].filter(e=>e.getBoundingClientRect().right>innerWidth+1).slice(0,8).map(e=>({tag:e.tagName,cls:e.className,right:e.getBoundingClientRect().right,parent:e.parentElement?.className}))));
  check(!overflow,label+' fits '+width+'/'+size);
  check(await page.locator('.finance-match-workspace button,.finance-match-workspace input:not([type=hidden]):not([type=checkbox]),.finance-match-workspace select,.finance-match-workspace summary').evaluateAll(nodes=>nodes.filter(n=>n.getClientRects().length).every(n=>n.getBoundingClientRect().height>=43.5)),label+' has44px controls');views++;
 }
 await page.evaluate(()=>document.documentElement.style.fontSize='16px');await page.setViewportSize({width:390,height:1000});
}
async function submit(page,action,button){
 const formId=await button.evaluate(node=>node.form?.id||''),form=formId?page.locator('#'+formId):button.locator('xpath=ancestor::form[1]');const nonce=crypto.randomBytes(12).toString('hex');await form.evaluate((node,value)=>node.dataset.ownMatchingSubmit=value,nonce);
 const matches=r=>r.method()==='POST'&&new URLSearchParams(r.postData()||'').get('action')===action;
 const request=page.waitForRequest(matches),response=page.waitForResponse(r=>matches(r.request())),loaded=activeJs?Promise.resolve():page.waitForNavigation({waitUntil:'domcontentloaded'});
 await button.press('Enter');const [sent]=await Promise.all([request,response,loaded]);if(activeJs)await page.waitForFunction(value=>!document.querySelector('[data-own-matching-submit="'+value+'"]'),nonce);
 // The old form can disappear before deferred validation and focus handlers run.
 // Wait for the new document before entering the next amount and pressing Enter.
 await page.waitForLoadState('load');
 return new URLSearchParams(sent.postData());
}
const original=page=>page.locator('[data-finance-match-form]');
const save=page=>original(page).locator('button.btn-solid');
const review=page=>original(page).locator('button[name=review_match]');
const body=(params,cents)=>({key:params.get('request_key'),source:params.get('transaction_id'),entry:params.get('entry_id'),cents});
async function receiptSearch(page,query,en){
 const field=page.locator('[name=match_q]:not([type=hidden])');await field.fill(query);const form=field.locator('xpath=ancestor::form[1]');await Promise.all([page.waitForURL(u=>u.searchParams.get('match_q')===query),form.getByRole('button',{name:en?'Search':'Suchen',exact:true}).click()]);
}
async function ownSearch(page,id,en){
 const source=new URL(page.url()).searchParams.get('transaction');
 const field=page.locator('[name=own_q]:not([type=hidden])');
 check(await field.count()===0,'closed account search has no hidden results');
 await page.locator('#own-movement a.bank-match-link').click();
 await field.waitFor();
 check(new URL(page.url()).searchParams.get('transaction')===source,'own-account picker retains this movement');
 await field.fill(id);const form=field.locator('xpath=ancestor::form[1]');await Promise.all([page.waitForURL(u=>u.searchParams.get('own_q')===id),form.getByRole('button',{name:en?'Search counterpart movements':'Gegenumsätze suchen',exact:true}).click()]);
}
async function exactRetry(context,origin,query,params,source){
 const response=await context.request.post(bank(origin,query),{form:Object.fromEntries(params),maxRedirects:0});check(response.status()===303&&new URL(response.headers().location,origin).searchParams.get('transaction')===source,'exact accepted actual form rereads the same original outcome without another movement');
}
try{
 const profiles=fixture.data.profiles.filter(p=>!process.env.DVM_BANK_MATCHING_CASE||process.env.DVM_BANK_MATCHING_CASE===p.tag);
 if(!profiles.length)throw Error('Requested matching browser profile is unavailable.');
 for(const [index,profile] of profiles.entries()){
  stage=profile.tag;activeJs=profile.js;const en=profile.locale==='en',origin=fixture.origins[profile.app],data=fixture.data.cases[profile.tag];console.log('Bank matching '+stage);
  const context=await browser.newContext({javaScriptEnabled:profile.js,viewport:{width:390,height:1000},hasTouch:true,serviceWorkers:'block',extraHTTPHeaders:{'X-Owned-Bank-Matching-Client':String(index+1)}});await context.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():(external++,route.abort()));
  const page=await context.newPage();activePage=page;page.on('pageerror',e=>errors.push(e.message));await login(page,origin,'admin',profile.locale);
  const scope={account:fixture.data.bank,bank_page:'2',bank_from:'2021-06-01',bank_to:'2021-06-01',bank_direction:'income',bank_amount:'100,00'};const result={allocations:[]};
  stage=profile.tag+' receipt';
  const started=performance.now();
  await go(page,bank(origin,{...scope,transaction:data.receipt_source}));
  await page.locator('[name=match_q]:not([type=hidden])').click({trial:true});
  console.log(JSON.stringify({profile:profile.tag,matchSearchReadyMs:Math.round(performance.now()-started)}));
  check(await page.locator('script[src*="photo-editor.js"],script[src*="live-uploads.js"],script[src*="native-richtext.js"]').count()===0,'matching opens without unrelated editors');
  check(await page.locator('script[src*="settings.js"]').count()===1,'finance read-only controls remain available');
  const currentDues=page.locator('.bank-dues-links a[href*="dues_panel=current"]');
  check(await currentDues.count()===1 && await page.locator('[name=payer_choice],[name=past_payer]').count()===0,'ordinary receipts load no hidden member lists');
  check((await currentDues.innerText()).includes(en?'Match a membership fee':'Mitgliedsbeitrag zuordnen'),'localized link to membership fees');
  await currentDues.click();
  const payer=page.locator('#bank-dues[open] [name=payer_choice]');
  await payer.waitFor({state:'attached'});
  check((await payer.textContent()).includes('Synthetic Payer') && new URL(page.url()).searchParams.get('bank_page')==='2','member choices open on the original filtered movement');
  await go(page,bank(origin,{...scope,transaction:data.receipt_source}));
  const formerDues=page.locator('.bank-dues-links a[href*="dues_panel=former"]');
  check((await formerDues.innerText()).includes('2021'),'previous contribution year remains visible');
  await formerDues.click();
  await page.locator('#bank-former[open] [name=past_payer]').waitFor({state:'attached'});
  check(await page.locator('#bank-former [name=transaction_id]').inputValue()===data.receipt_source,'former member form keeps the exact original');
  await go(page,bank(origin,{...scope,transaction:data.receipt_source}));
  await receiptSearch(page,data.receipt_number,en);
  let form=page.locator('form:has([name=entry_id][value="'+data.receipt+'"])[method=post]');await form.locator('[name=amount]').fill('30,007');const firstKey=await form.locator('[name=request_key]').inputValue();await submit(page,'allocate',form.getByRole('button',{name:en?'Allocate':'Zuordnen',exact:true}));
  check(await original(page).locator('[name=amount]').inputValue()==='30,007'&&await original(page).locator('[name=request_key]').inputValue()===firstKey,'actual failed receipt amount keeps its whole invalid input and original key');
  await original(page).locator('[name=amount]').fill('30,00');await page.locator('[name=match_q]:not([type=hidden])').fill('No actual matching receipt '+profile.tag);const implicit=await submit(page,'allocate',page.locator('[name=match_q]:not([type=hidden])'));check(implicit.get('match_move')==='all:search','implicit Enter in the retained search runs only whole-form browsing');
  check(await original(page).locator('[name=entry_id]').inputValue()===data.receipt&&await original(page).locator('[name=amount]').inputValue()==='30,00'&&await original(page).locator('[name=entry_version]').inputValue()==='1','no-script actual source search retains edited amount and original checked target outside its current page');
  check(!page.url().includes(firstKey)&&!page.url().includes('30%2C00'),'original allocation input and retry identity stay out of navigation URLs');
  await page.locator('[name=match_q]:not([type=hidden])').fill('');await submit(page,'allocate',original(page).locator('[name=match_move][value="all:search"]'));
  const receiptPager=page.locator('.finance-match-pager').filter({has:page.locator('button[value^="receipt:page:"]')});await submit(page,'allocate',receiptPager.locator('button[value="receipt:page:2"]'));
  check(await original(page).locator('[name=entry_id]').inputValue()===data.receipt&&await original(page).locator('[name=request_key]').inputValue()===firstKey&&new URL(page.url()).searchParams.get('match_page')==='2','actual page2 browsing preserves the original selection and same key');
  await fit(page,'retained off-page receipt');const first=await submit(page,'allocate',save(page));result.allocations.push(body(first,3000));check(await original(page).count()===0,'confirmed allocation closes its private pending selection');
  await receiptSearch(page,data.receipt_number,en);form=page.locator('form:has([name=entry_id][value="'+data.receipt+'"])[method=post]');check(await form.locator('[name=amount]').inputValue()==='70.00','current remaining receipt amount is distinct from the earlier thirty-euro original');const second=await submit(page,'allocate',form.getByRole('button',{name:en?'Allocate':'Zuordnen',exact:true}));result.allocations.push(body(second,7000));await exactRetry(context,origin,{...scope,transaction:data.receipt_source},first,data.receipt_source);
  stage=profile.tag+' receipt to bank';const reverseUrl=origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'finance',tab:'receipts',entry:data.reverse_receipt,payment_match:'1',match_account:fixture.data.bank,bank_page:'2'});await go(page,reverseUrl);await receiptSearch(page,data.reverse_source,en);
  form=page.locator('form:has([name=transaction_id][value="'+data.reverse_source+'"])').filter({has:page.locator('[name=action][value=allocate]')});await form.locator('[name=amount]').fill('7,001');const reverseKey=await form.locator('[name=request_key]').inputValue();await submit(page,'allocate',form.getByRole('button',{name:en?'Allocate':'Zuordnen',exact:true}));
  check(await original(page).locator('[name=transaction_id]').inputValue()===data.reverse_source&&await original(page).locator('[name=request_key]').inputValue()===reverseKey,'actual reverse invoice matching retains its original actual movement and retry identity');
  await original(page).locator('[name=amount]').fill('7,00');await page.locator('[name=match_q]:not([type=hidden])').fill('No reverse bank source '+profile.tag);await submit(page,'allocate',page.locator('[name=match_q]:not([type=hidden])'));
  check(await original(page).locator('[name=transaction_id]').inputValue()===data.reverse_source&&await original(page).locator('[name=amount]').inputValue()==='7,00'&&new URL(page.url()).searchParams.get('match_account')===fixture.data.bank,'actual reverse source search keeps edited input and the exact original account context outside its current result');await fit(page,'retained invoice to bank source');const reversed=await submit(page,'allocate',save(page));result.allocations.push(body(reversed,700));
  const repeated=await context.request.post(reverseUrl,{form:Object.fromEntries(reversed),maxRedirects:0});check(repeated.status()===303&&new URL(repeated.headers().location,origin).searchParams.get('entry')===data.reverse_receipt,'exact reverse partial-payment retry reads its existing original while an outstanding amount remains');
  stage=profile.tag+' withdrawal';await go(page,bank(origin,{...scope,transaction:data.withdrawal}));await ownSearch(page,data.withdrawal_cash,en);form=page.locator('form:has([name=other_id][value="'+data.withdrawal_cash+'"])[method=post]');await form.locator('[name=amount]').fill('100,001');await form.locator('[name=reason]').fill('0 ursprüngliche Abhebung '+profile.tag);const withdrawalKey=await form.locator('[name=request_key]').inputValue();await submit(page,'internal-link',form.getByRole('button',{name:en?'Allocate as own-account transfer':'Als eigenen Geldtransfer zuordnen',exact:true}));
  await original(page).locator('[name=amount]').fill('100,00');await original(page).locator('[name=reason]').fill('0 ganze Abhebung <&> ä🙂\nOriginal '+profile.tag);await page.locator('[name=own_q]:not([type=hidden])').fill('No matching actual counterpart '+profile.tag);const browsed=await submit(page,'internal-link',page.locator('button[form="finance-match-original-form"][value="own:search"]'));
  check((await original(page).locator('[name=reason]').inputValue()).replaceAll('\r\n','\n')===browsed.get('reason').replaceAll('\r\n','\n')&&await original(page).locator('[name=other_id]').inputValue()===data.withdrawal_cash,'actual counterpart search preserves whole multiline reason and original real cash source');
  const feePage=await context.newPage();feePage.on('pageerror',e=>errors.push(e.message));await go(feePage,bank(origin,{transaction:data.withdrawal,account:fixture.data.bank}));await receiptSearch(feePage,data.fee_number,en);const feeForm=feePage.locator('form:has([name=entry_id][value="'+data.fee+'"])[method=post]');const fee=await submit(feePage,'allocate',feeForm.getByRole('button',{name:en?'Allocate':'Zuordnen',exact:true}));result.allocations.push(body(fee,300));await feePage.close();
  await submit(page,'internal-link',save(page));check(await original(page).locator('[name=transaction_version]').inputValue()==='1'&&await original(page).locator('[name=other_version]').inputValue()==='1'&&await original(page).locator('[name=request_key]').inputValue()===withdrawalKey,'actual concurrent fee refusal keeps both original checked versions and key instead of silently accepting the newer source');
  await submit(page,'internal-link',review(page));check(await original(page).locator('[name=transaction_version]').inputValue()==='2'&&await original(page).locator('[name=other_version]').inputValue()==='1'&&await original(page).locator('[name=request_key]').inputValue()===withdrawalKey&&await original(page).locator('[name=amount]').inputValue()==='100,00','explicit actual review changes only checked versions and keeps the original payment intention');await fit(page,'reviewed actual withdrawal');const withdrawal=await submit(page,'internal-link',save(page));result.withdrawal={key:withdrawal.get('request_key'),reason:withdrawal.get('reason'),cents:10000};await exactRetry(context,origin,{transaction:data.withdrawal},withdrawal,data.withdrawal);
  stage=profile.tag+' deposit';await go(page,bank(origin,{transaction:data.deposit,account:fixture.data.bank}));await ownSearch(page,data.deposit_cash,en);form=page.locator('form:has([name=other_id][value="'+data.deposit_cash+'"])[method=post]');await form.locator('[name=reason]').fill('0 tatsächliche Einzahlung '+profile.tag);const deposit=await submit(page,'internal-link',form.getByRole('button',{name:en?'Allocate as own-account transfer':'Als eigenen Geldtransfer zuordnen',exact:true}));result.deposit={key:deposit.get('request_key'),reason:deposit.get('reason'),cents:5000};await exactRetry(context,origin,{transaction:data.deposit},deposit,data.deposit);
  stage=profile.tag+' actual cash';await go(page,bank(origin,{transaction:data.record_cash,account:fixture.data.bank}));const fresh=page.locator('form:has([name=action][value=internal-cash])');await fresh.locator('xpath=ancestor::details[1]').locator('summary').click();await fresh.locator('[name=cash_account]').selectOption(data.cash);await fresh.locator('[name=cash_date]').fill('2021-06-01');await fresh.locator('[name=reason]').fill('0 tatsächliches Bargeld '+profile.tag);await fresh.locator('[name=cash_confirm]').evaluate(node=>node.required=false);await submit(page,'internal-cash',fresh.getByRole('button',{name:en?'Record and allocate cash movement':'Bargeldbewegung erfassen und zuordnen',exact:true}));
  check(await original(page).locator('[name=cash_account]').inputValue()===data.cash&&await original(page).locator('[name=cash_date]').inputValue()==='2021-06-01'&&!(await original(page).locator('[name=cash_confirm]').isChecked()),'server refuses unconfirmed cash and retains the actual cash account and date');
  await original(page).locator('[name=reason]').fill('0 tatsächliches Bargeld <&> ä🙂\nEigenes Original '+profile.tag);await submit(page,'internal-cash',review(page));check(!(await original(page).locator('[name=cash_confirm]').isChecked()),'pure cash review does not inherit a previous cash confirmation');await fit(page,'actual cash consent');await original(page).locator('[name=cash_confirm]').check();const cash=await submit(page,'internal-cash',save(page));result.cash={key:cash.get('request_key'),reason:cash.get('reason'),cents:1300};await exactRetry(context,origin,{transaction:data.record_cash},cash,data.record_cash);
  stage=profile.tag+' pending isolation';await go(page,bank(origin,{transaction:data.pending,account:fixture.data.bank}));await ownSearch(page,data.pending_cash,en);form=page.locator('form:has([name=other_id][value="'+data.pending_cash+'"])[method=post]');await form.locator('[name=amount]').fill('0');const privateReason='Private pending original <&> ä🙂 '+profile.tag;await form.locator('[name=reason]').fill(privateReason);await submit(page,'internal-link',form.getByRole('button',{name:en?'Allocate as own-account transfer':'Als eigenen Geldtransfer zuordnen',exact:true}));const nonce=await original(page).locator('[name=match_draft]').inputValue();const pendingUrl=bank(origin,{transaction:data.pending,match_draft:nonce});await go(page,pendingUrl);check(await original(page).locator('[name=amount]').inputValue()==='0'&&await original(page).locator('[name=reason]').inputValue()===privateReason,'same actor resumes the complete unconfirmed personal selection with literal zero');await fit(page,'personal pending source');result.pending={url:pendingUrl,nonce};
  accepted[profile.tag]=result;await context.close();
  for(const [role,offset] of [['reader',20],['foreign',40]]){
   const other=await browser.newContext({javaScriptEnabled:profile.js,extraHTTPHeaders:{'X-Owned-Bank-Matching-Client':String(index+offset)}});await other.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():(external++,route.abort()));const otherPage=await other.newPage();otherPage.on('pageerror',e=>errors.push(e.message));await login(otherPage,origin,role,profile.locale);await go(otherPage,pendingUrl);
   check(await original(otherPage).count()===0&&!(await otherPage.locator('body').innerText()).includes(privateReason),'another '+role+' cannot inherit the personal unsaved source or raw reason');
   if(role==='reader')check(await otherPage.locator('[data-transaction-remaining]').count()===1&&await otherPage.locator('.finance-match-workspace form[method=post]').count()===0,'current financial reader sees the real source without mutation controls');
   await go(otherPage,origin+'/account?section=language');const csrf=await otherPage.locator('form:has([name=operation][value=select-language]) [name=csrf]').inputValue();const denied=await other.request.post(bank(origin,{transaction:data.pending}),{form:{csrf,action:'internal-link',review_match:'1',transaction_id:data.pending,transaction_version:'1',other_id:data.pending_cash,other_version:'1',amount:'10',reason:'Denied review',request_key:crypto.randomBytes(16).toString('hex')}});const alerts=await otherPage.evaluate(html=>[...new DOMParser().parseFromString(html,'text/html').querySelectorAll('[role=alert],.error')].map(n=>n.textContent),await denied.text());check(alerts.some(text=>role==='reader'?/Finanzschreibberechtigung|finance write permission/i.test(text):/nicht verfügbar|unavailable/i.test(text)),'actual own-session '+role+' review respects current permission and club boundary');await other.close();
  }
 }
 check(external===0&&errors.length===0,'all actual matching contexts stay local without script errors');fs.writeFileSync(fixture.root+'/matching-results.json',JSON.stringify({accepted}));console.log(JSON.stringify({suite:'bank-matching-interface-browser',checks,views,profiles:profiles.length,external_actions:external}));
}catch(error){console.error('Bank matching stage '+stage);for(const context of browser.contexts())for(const page of context.pages()){fs.writeFileSync('/workspace/kulturhus-gen43-browser-failure.html',await page.content(),{mode:0o600});await page.screenshot({path:'/workspace/kulturhus-gen43-browser-failure.png',fullPage:false}).catch(()=>{});console.error(JSON.stringify({url:page.url(),alerts:await page.locator('[role=alert],.error').allTextContents()}));}throw error;}finally{await browser.close();}
