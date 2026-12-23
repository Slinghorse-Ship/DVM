import crypto from 'node:crypto';
import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(process.argv[2],'utf8')),data=f.data;
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE),browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,accountingReads=0,fonts=0,profiles=0,clients=0,external=0,unexpectedPosts=0,rejected=0,accepted=0,dialogs=0,active=null;const unexpectedRequests=[],errors=[],assets=[],roles=[],refusals=[],cache=new Map();
const check=(v,label)=>{if(!v)throw Error(label);checks++;console.log('PASS '+label);};
const route=(origin,extra={})=>origin+'/vereinsverwaltung/?'+new URLSearchParams(Object.fromEntries(Object.entries({view:'finance',tab:'inbox',...extra}).filter(([,v])=>v!==undefined)));
async function context(origin,js){const c=await browser.newContext({viewport:{width:390,height:1000},hasTouch:true,javaScriptEnabled:js,serviceWorkers:'block',extraHTTPHeaders:{'X-Owned-Outgoing-Invoice-Client':String(++clients)}});c.on('page',p=>{active=p;p.setDefaultNavigationTimeout(60000);p.setDefaultTimeout(60000);p.on('pageerror',e=>errors.push(e.message));p.on('dialog',async d=>{dialogs++;await d.dismiss();});});await c.route('**/*',async r=>{const u=new URL(r.request().url());if(u.origin!==origin){external++;return r.abort();}if(r.request().method()==='POST'&&u.pathname==='/vereinsverwaltung/'){const wire=new URLSearchParams(await new Response(r.request().postDataBuffer(),{headers:{'content-type':r.request().headers()['content-type']||'application/x-www-form-urlencoded'}}).formData());if(u.searchParams.get('view')==='settings'&&u.searchParams.get('tab')==='account'&&u.searchParams.get('account_native')==='1'&&wire.get('operation')==='select-language')return r.continue();if(u.searchParams.get('invoice_accounting_suggestions')==='1'&&[data.doc,data.open].includes(wire.get('doc'))&&!wire.has('action'))accountingReads++;else{if(wire.get('action')!=='create-entry'||(wire.has('invoice_read')&&!/^(?:refresh|supplier|supplier_clear|position_add|position_(?:edit|remove|inventory_add|inventory_remove|location):(?:0|[1-4]?[0-9]))$/.test(wire.get('invoice_read')))){unexpectedPosts++;unexpectedRequests.push({url:u.pathname+u.search,action:wire.get('action')});return r.abort();}accepted++;}}if(r.request().method()==='GET'&&Object.hasOwn(f.static_assets||{},u.pathname))return r.fulfill({status:200,contentType:u.pathname.endsWith('.css')?'text/css; charset=utf-8':'text/javascript; charset=utf-8',body:fs.readFileSync(f.static_assets[u.pathname])});if(r.request().method()==='GET'&&/\.(?:css|js|mjs|svg|png|woff2?)$/.test(u.pathname)){let saved=cache.get(u.href);if(!saved){const response=await r.fetch({timeout:60000});if(!response.ok()){assets.push({url:u.href,status:response.status()});return r.abort();}const headers=response.headers();delete headers['set-cookie'];saved={status:response.status(),headers,body:await response.body()};cache.set(u.href,saved);}return r.fulfill(saved);}return r.continue();});return c;}
async function go(p,url){const r=await p.goto(url,{waitUntil:'load'});check(r.status()<500,'actual original incoming invoice GET has no server failure '+r.status());return r;}
async function settled(p){await p.waitForLoadState('domcontentloaded');await p.waitForFunction(()=>!document.getElementById('main')?.hasAttribute('aria-busy'));}
async function login(p,origin,role,locale){await go(p,origin+'/login');await p.locator('[name=email]').fill(f.accounts[role].email);await p.locator('[name=password]').fill(f.password);await Promise.all([p.waitForURL(u=>u.pathname==='/vereinsverwaltung/'),p.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).click()]);await go(p,origin+'/account?section=language');const form=p.locator('form:has([name=operation][value=select-language])');await form.locator('[name=interface_locale]').selectOption(locale);await Promise.all([p.waitForNavigation(),form.getByRole('button').click()]);return await p.locator('form:has([name=operation][value=select-language]) [name=csrf]').inputValue();}
async function fit(p,root,label){const saved=await root.evaluateHandle(el=>[el,...el.querySelectorAll('*')].map(el=>({el,size:parseFloat(getComputedStyle(el).fontSize),inline:el.style.fontSize}))),base=await root.evaluate(el=>parseFloat(getComputedStyle(el).fontSize));for(const width of[320,820,1440])for(const scale of[100,200]){await p.setViewportSize({width,height:1000});await p.evaluate(([rows,scale])=>{for(const row of rows)row.el.style.fontSize=row.size*scale/100+'px';},[saved,scale]);fonts++;check(Math.abs(await root.evaluate(el=>parseFloat(getComputedStyle(el).fontSize))-base*scale/100)<.1,'actual invoice guidance text scales '+label+' '+width+' '+scale);const m=await root.evaluate(el=>({fits:el.scrollWidth<=el.clientWidth+1&&el.getBoundingClientRect().right<=innerWidth+1,small:[...el.querySelectorAll('input:not([type=hidden]),select,a.btn,button,summary')].filter(n=>{if(n.getAttribute('aria-hidden')==='true'||getComputedStyle(n).visibility==='hidden')return false;const clipped=n.closest('.live-upload-native');if(clipped&&getComputedStyle(clipped).clipPath==='inset(50%)')return false;const target=n.matches('[type=checkbox],[type=radio]')?n.closest('label')||n:n;const r=target.getBoundingClientRect();return r.width>0&&r.height>0&&(r.width<43.9||r.height<43.9);}).map(n=>({tag:n.tagName,name:n.getAttribute('name')}))}));if(!m.fits||m.small.length)console.log('ACTUAL INVOICE OVERVIEW LAYOUT '+JSON.stringify(m));check(m.fits&&!m.small.length,'actual whole recovery original fields and forty-four pixel controls fit '+label+' '+width+' '+scale);}await p.evaluate(rows=>{for(const row of rows)row.el.style.fontSize=row.inline;},saved);await saved.dispose();await p.setViewportSize({width:390,height:1000});}
const variants=[];for(const app of['front','direct'])for(const js of[true,false])for(const locale of['de','en'])variants.push({app,js,locale,tag:app+'-'+(js?'js':'nojs')+'-'+locale});
async function submit(p,form,operation){
 const section=operation==='refresh'?form.locator('#invoice-review-payment'):form;
 const button=section.locator('[name=invoice_read][value="'+operation+'"]').first();
 const closed=button.locator('xpath=ancestor::details[not(@open)]');
 for(let i=await closed.count();i>0;i--)await closed.first().locator(':scope > summary').click();
 await Promise.all([p.waitForNavigation({waitUntil:'load'}),button.click()]);
 await settled(p);
}
const pairs=form=>form.evaluate(el=>[...new FormData(el)].filter(([k])=>k!=='csrf'&&k!=='invoice_read'));
const canonical=rows=>JSON.stringify(rows.map(([k,v])=>[k,v.replace(/\r\n/g,'\n')]).sort((a,b)=>a[0].localeCompare(b[0])||a[1].localeCompare(b[1])));
const rawPost=async(c,url,rows,csrf,patch={})=>{
 const names=new Set(Object.keys(patch));
 return c.request.post(url,{headers:{'content-type':'application/x-www-form-urlencoded'},data:new URLSearchParams([...rows.filter(([k])=>!names.has(k)),...Object.entries(patch),['csrf',csrf]]).toString()});
};
async function projection(p,html){return p.evaluate(html=>{const d=new DOMParser().parseFromString(html,'text/html'),root=d.querySelector('[data-invoice-draft-state]');return{state:root?.dataset.invoiceDraftState??null,text:root?.textContent??'',forms:root?.querySelectorAll('form').length??0,fields:[...(root?.querySelectorAll('form input:not([name=csrf]),form select')??[])].map(n=>[n.name,n.value]),sourceForm:root?.querySelector('[data-invoice-draft-source-review]')?.getAttribute('action')??null,originalLinks:[...(root?.querySelectorAll('a')??[])].filter(a=>a.href.includes('document_file')||a.href.includes('inbox_doc=')).length,confirmation:d.querySelector('[data-invoice-review-form]')!==null};},html);}
const saveMode=process.argv[3]==='save';
const versionPairs=form=>form.evaluate(el=>({key:el.elements.namedItem('request_key').value,version:el.elements.namedItem('inbox_version').value,tail:el.elements.namedItem('invoice_form_complete').value}));
async function nativePostPage(p,url,rows,csrf,patch={}){
 const names=new Set(Object.keys(patch));const fields=[...rows.filter(([k])=>!names.has(k)),...Object.entries(patch),['csrf',csrf]];
 await Promise.all([p.waitForNavigation({waitUntil:'load'}),p.evaluate(({url,fields})=>{const f=document.createElement('form');f.method='post';f.action=url;for(const[name,value]of fields){const n=document.createElement('input');n.type='hidden';n.name=name;n.value=value;f.append(n);}document.body.append(f);f.submit();},{url,fields})]);await settled(p);
}
async function openPositions(p){const d=p.locator('details.invoice-review-positions');if(!await d.evaluate(el=>el.open))await d.locator(':scope > summary').click();}
async function fillNativeRow(p,index,amount='6,00'){
 const row=p.locator('[data-native-position="'+index+'"]');const prefix='invoice_positions['+index+']';
 for(const[field,value]of Object.entries({description:'0 original position '+index+' <&> ä🙂',amount,quantity:'1',unit:'Stück',unit_price:amount,calculation_note:'0',source_hint:'0 complete original\nline '+index}))await row.locator('[name="'+prefix+'['+field+']"]').fill(value);
 if(!await row.locator('.invoice-native-accounting').evaluate(el=>el.open))await row.locator('.invoice-native-accounting > summary').click();
 for(const[field,value]of Object.entries({tax_rate:'0',price_basis:'gross',sphere:'1',account:'68150',booking_key:'',input_tax:'none'}))await row.locator('[name="'+prefix+'['+field+']"]').selectOption(value);
 return row;
}
async function apiFifty(p,c,origin,rows,csrf,doc,amount='12,00',includeInventory=true){
 const key=rows.find(([name])=>name==='request_key')?.[1]||crypto.randomUUID().replaceAll('-',''),base=rows.filter(([name])=>!name.startsWith('invoice_positions[')&&!['invoice_read','request_key','invoice_form_complete','inbox_doc','use_invoice_positions','positions_reviewed','amount'].includes(name));
 const wire=new URLSearchParams([['invoice_read','refresh'],...base,['inbox_doc',doc],['request_key',key],['amount',amount],['csrf',csrf]]);
 for(let i=0;i<50;i++){for(const[k,v]of Object.entries({...data.row,description:'0 full fifty '+i,amount:includeInventory?'12,00':'0,24',unit_price:includeInventory?'12,00':'0,24',account:includeInventory?data.row.account:'68150'}))wire.append('invoice_positions['+i+']['+k+']',v);if(includeInventory)for(const[k,v]of Object.entries(data.new_item))wire.append('invoice_positions['+i+'][new_item]['+k+']',v);}
 if(!includeInventory){wire.append('use_invoice_positions','1');wire.append('positions_reviewed','1');}
 wire.append('invoice_form_complete',key);return {wire,key,response:await c.request.post(route(origin,{inbox_doc:doc}),{headers:{'content-type':'application/x-www-form-urlencoded'},data:wire.toString()})};
}
// Replay a synthetic extraction only. The real form requests the contact
// through the authenticated manager endpoint, with no contact or invoice write.
async function checkIssuerLookup(){
 const origin=f.origins.front,c=await context(origin,true),p=await c.newPage();
 try{
  await login(p,origin,'admin','de');
  await go(p,route(origin,{inbox_doc:data.doc}));
  const form=p.locator('[data-invoice-review-form]');
  const issuer=data.company.name.replace(' ','   ').toUpperCase();
  const extraction={state:'ready',fields:{Rechnungssteller:issuer,Währung:'EUR',Belegart:'Rechnung','Rechnungsbetrag brutto':'22.60'},
   tax_hint:{rate:'19',mixed:false,check:false},items:[]};
  await p.route(u=>u.origin===origin&&u.searchParams.get('invoice_recognition')==='1',
   r=>r.fulfill({json:{result:extraction}}));
  const [response]=await Promise.all([
   p.waitForResponse(r=>new URL(r.url()).searchParams.get('invoice_supplier_options')==='1',{timeout:12000}),
   form.locator('[data-recognition-run]').click()
  ]);
  const result=await response.json();
  check(response.ok()&&result.issuer===issuer&&result.total===1,'authenticated supplier lookup uses the complete normalized issuer');
  await p.waitForFunction(id=>document.querySelector('[name=supplier_contact]').value===id,data.company.id,{timeout:5000});
  check(await form.locator('[name=counterparty]').inputValue()===data.company.name
    &&await form.locator('[name=supplier_version]').inputValue()===String(data.company.version),
    'mobile recognition selects the original name and current version before saving');
  const rate=form.locator('[name=classification_vat_rate]'),area=form.locator('[data-classification-area]');
  check(await rate.inputValue()==='19','read invoice proposes the supported rate');
  await rate.selectOption('7');
  await area.selectOption('asset');await form.locator('[data-classification-asset-kind]').selectOption('equipment');
  check((await form.locator('[data-classification-status]').innerText()).includes('Zweckbetrieb'),'equipment preview honours the same club preference as total-only save');
  extraction.tax_hint={rate:'',mixed:true,check:false};
  extraction.items=[{name:'Buch',gross_amount:'10.70',tax_rate:'7'},{name:'Bühnenpodest 2 x 1 m',gross_amount:'11.90',tax_rate:'19'}];
  await form.locator('[data-recognition-run]').click();
  await form.locator('[data-tax-hint]').filter({hasText:'Mehrere Steuersätze'}).waitFor();
  check(await rate.inputValue()==='7','a second extraction preserves the manually chosen header rate');
  await form.locator('[data-open-lines]').click();
  await form.locator('[data-position-adopt]').click();
  const lines=form.locator('[data-position-editor] > fieldset');
  await lines.nth(0).locator('[data-line-activity]').selectOption('membership');
  const item=lines.nth(1),offer=item.locator('[data-line-suggestion]');
  check(await offer.isVisible()&&(await offer.innerText()).includes('06300')&&await offer.locator('[data-line-sphere]').inputValue()==='3'
    &&await item.locator('[data-field=account]').inputValue()==='','imported equipment shows the club suggestion without assigning the account');
  await p.setViewportSize({width:320,height:900});
  check(await offer.evaluate(el=>el.clientWidth>0&&el.scrollWidth<=el.clientWidth+1&&el.getBoundingClientRect().right<=innerWidth+1),'item suggestion and manual correction fit a narrow screen');
  await item.locator('[data-accept-line]').click();
  const snapshot=()=>lines.evaluateAll(elements=>elements.map(row=>['tax_rate','sphere','account','input_tax','booking_key'].map(key=>row.querySelector('[data-field='+key+']').value)));
  const before=await snapshot();
  check(before[0].slice(0,3).join('/')==='7/1/66310'&&before[1].slice(0,3).join('/')==='19/3/06300','mixed lines preserve imported rates and separate user choices');
  await form.locator('[name=payment_source]').selectOption('club');
  const paidOn=form.locator('[name=club_paid_on]'),note=form.locator('[name=club_payment_note]');
  check(await paidOn.isVisible()&&await note.isVisible()&&await paidOn.evaluate(e=>e.validity.valueMissing)&&await note.evaluate(e=>e.validity.valueMissing),'full club payment requires a real date and explanation');
  await paidOn.fill('2025-01-02');await note.fill('Test card');
  await form.locator('[name=payment_source]').selectOption('none');
  check(await paidOn.isDisabled()&&await note.isDisabled()&&!await paidOn.isVisible(),'switching to open omits stale payment details');
  await form.locator('[name=payment_source]').selectOption('club');
  check(await note.inputValue()==='Test card'&&await paidOn.inputValue()==='2025-01-02','switching back retains entered details');
  await area.selectOption('uncertain');
  check(JSON.stringify(before)===JSON.stringify(await snapshot())&&!await rate.evaluate(el=>el.required),'payment and header changes never rewrite line VAT, sphere, account, input tax or booking key');
  await lines.first().locator('[data-line-activity]').selectOption('uncertain');
  const after=await snapshot();
  check(after[0].slice(0,3).join('/')==='7//'&&after[1].join('/')===before[1].join('/'),'deferring one assignment retains its VAT and every other line');
  const lookup=p.waitForResponse(r=>new URL(r.url()).searchParams.get('invoice_accounting_suggestions')==='1',{timeout:15000});
  await form.locator('[data-classification-special]').selectOption('none');
  await area.selectOption('club');
  const history=await lookup;
  check(history.ok()&&(await history.json()).suggestions.every(item=>item===null),'authenticated history endpoint returns no unrelated classifications');
  check(JSON.stringify(await snapshot())===JSON.stringify(after),'reading previous bookings preserves current choices');
  for(const width of [320,390,1280]){
   await p.setViewportSize({width,height:900});
   check(await form.locator('[data-invoice-classification]').evaluate(el=>el.scrollWidth<=el.clientWidth+1),'tax guide fits at width '+width);
   check(await form.locator('[data-invoice-supplier]').evaluate(el=>el.scrollWidth<=el.clientWidth+1),
     'supplier chooser fits the invoice at width '+width);
  }
 }finally{await c.close();}
}
try{
 if(saveMode){
  await checkIssuerLookup();
  const saved=[];
  for(const app of['front','direct']){
   const origin=f.origins[app],c=await context(origin,false),p=await c.newPage();await login(p,origin,'admin','en');await go(p,route(origin,{inbox_doc:data.save_docs[app]}));let form=p.locator('[data-invoice-review-form]');await form.locator('[name=supplier_contact]').selectOption(data.company.id);await form.locator('[name=amount]').fill('12,00');await form.locator('[name=classification_vat_rate]').selectOption('0');await submit(p,form,'supplier');form=p.locator('[data-invoice-review-form]');
   if(app==='front'){
    await openPositions(p);await submit(p,form,'position_add');await fillNativeRow(p,0);await submit(p,p.locator('[data-invoice-review-form]'),'position_add');await fillNativeRow(p,1);await submit(p,p.locator('[data-invoice-review-form]'),'position_inventory_add:1');form=p.locator('[data-invoice-review-form]');await form.locator('[name="invoice_positions[1][new_item][home_location]"]').selectOption(data.location.id);await form.locator('[name="invoice_positions[1][new_item][name]"]').fill('Rechnung speichern');await submit(p,form,'position_location:1');form=p.locator('[data-invoice-review-form]');await form.locator('[name=payment_source]').selectOption('private_advance');await submit(p,form,'refresh');form=p.locator('[data-invoice-review-form]');await form.locator('[name=reimbursement_contact]').selectOption(data.member);await form.locator('[name=invoice_recipient]').selectOption('club');await form.locator('[name=positions_reviewed]').check();
   }else{
    await form.locator('[name=payment_source]').selectOption('club');await submit(p,form,'refresh');
    form=p.locator('[data-invoice-review-form]');
    await form.locator('[name=club_paid_on]').fill('2025-01-02');
    await form.locator('[name=club_payment_note]').fill('Test card <&>');
    const rows=await pairs(form),csrf=await form.locator('[name=csrf]').inputValue();const fifty=await apiFifty(p,c,origin,rows,csrf,data.save_docs[app],'12,00',false);check(fifty.response.status()===200,'actual fifty-line save preparation is a readonly native operation');await nativePostPage(p,route(origin,{inbox_doc:data.save_docs[app]}),[...fifty.wire].filter(([k])=>k!=='csrf'),csrf);form=p.locator('[data-invoice-review-form]');check(await form.locator('[data-native-position]').count()===50,'all fifty native no-JS rows are actually rendered before saving');await form.locator('[name=positions_reviewed]').check();
   }
   form=p.locator('[data-invoice-review-form]');const original=await pairs(form),csrf=await form.locator('[name=csrf]').inputValue(),identity=await versionPairs(form),url=p.url();check(identity.key===identity.tail&&identity.version==='1','actual financial save keeps the original source key version and final field '+app);
   await Promise.all([p.waitForURL(u=>u.searchParams.get('tab')==='receipts'&&!!u.searchParams.get('entry')),form.locator('[data-invoice-save]').click({noWaitAfter:true})]);const entry=new URL(p.url()).searchParams.get('entry');check(!!entry,'actual full no-JS native save opens its precise new expense '+app);
   if(app==='direct'){
    const report=p.locator('[data-payment-reported]');
    check(await report.count()===1&&(await report.innerText()).includes('Test card <&>')&&await p.locator('[data-transfer-payment-form]').count()===0,'club payment survives save, displays the note safely and offers no new transfer');
    const reviewLink=p.locator('a[href*="inbox_doc="][href$="#invoice-payment"]').first();
    check(new URL(await reviewLink.getAttribute('href'),origin).searchParams.get('inbox_doc')===data.save_docs[app],'payment report leads back to the saved invoice');
    await reviewLink.click();await p.locator('[data-invoice-payment-entry="'+entry+'"]').waitFor({state:'attached'});
   }
   const repeat=await rawPost(c,url,original,csrf),state=await projection(p,await repeat.text());check(repeat.status()===200&&state.state==='saved'&&!state.confirmation,'same native no-JS outcome never repeats expense claim or inventory creation '+app);saved.push({app,entry,document:data.save_docs[app],request_key:identity.key,positions:app==='front'?2:50,private_advance:app==='front',new_inventory_items:app==='front'?1:0});await c.close();
  }
  check(!errors.length&&!assets.length&&!external&&!unexpectedPosts,'both actual full native no-JS saves have no unexpected external asset script or business actions');fs.writeFileSync(f.root+'/invoice-entry-save-results.json',JSON.stringify({checks,saved,external_requests:external,unexpected_business_posts:unexpectedPosts,javascript_errors:errors.length,asset_failures:assets.length},null,2)+'\n');
 }else{
  for(const v of variants){
   const origin=f.origins[v.app],c=await context(origin,v.js),p=await c.newPage();await login(p,origin,'admin',v.locale);roles.push('admin:'+v.tag);await go(p,route(origin,{inbox_doc:data.doc}));let form=p.locator('[data-invoice-review-form]');check(await form.locator('[data-review-step]').evaluateAll(ns=>ns.map(n=>n.dataset.reviewStep).join(','))==='data,purpose,payment','invoice entry follows its visible data assignment payment order '+v.tag);check(await form.locator('[data-invoice-accounting]').evaluate(n=>!n.closest('[data-purpose-wrapper]')),'mandatory tax questions are outside optional event linking '+v.tag);check(await p.locator('#rechnung-erfassen > h3').innerText()===(v.locale==='en'?'Record invoice':'Rechnung erfassen'),'actual entry heading follows DE EN '+v.tag);check(await form.locator('[data-invoice-save]').innerText()===(v.locale==='en'?'Save invoice':'Rechnung speichern'),'actual native save control follows DE EN '+v.tag);check(await form.locator('[name=supplier_contact] option[value="'+data.company.id+'"]').innerText()==='Rechnung speichern','human supplier name remains literal in both locales '+v.tag);
   await form.locator('[name=supplier_contact]').selectOption(data.company.id);await form.locator('[name=amount]').fill('12,00');await form.locator('[name=classification_vat_rate]').selectOption('0');await form.locator('details:has([name=notes]) > summary').click();await form.locator('[name=notes]').fill('0 own complete entry\nsecond <&> ä🙂');await submit(p,form,'supplier');form=p.locator('[data-invoice-review-form]');const identity=await versionPairs(form);await openPositions(p);
   if(!v.js){
    await submit(p,form,'position_add');let row=await fillNativeRow(p,0);const first=await row.evaluate(el=>[...el.querySelectorAll('[name]')].map(n=>[n.name,n.value]));await submit(p,p.locator('[data-invoice-review-form]'),'position_add');await fillNativeRow(p,1);await submit(p,p.locator('[data-invoice-review-form]'),'position_inventory_add:1');form=p.locator('[data-invoice-review-form]');check(await form.locator('[name="invoice_positions[1][new_item][location_version]"]').inputValue()==='0','new native inventory never adopts a storage version before review '+v.tag);await form.locator('[name="invoice_positions[1][new_item][home_location]"]').selectOption(data.location.id);await form.locator('[name="invoice_positions[1][new_item][name]"]').fill('Rechnung speichern');await submit(p,form,'refresh');form=p.locator('[data-invoice-review-form]');check(await form.locator('[name="invoice_positions[1][new_item][location_version]"]').inputValue()==='0','unrelated refresh retains unreviewed original storage version '+v.tag);await submit(p,form,'position_location:1');form=p.locator('[data-invoice-review-form]');check(await form.locator('[name="invoice_positions[1][new_item][location_version]"]').inputValue()==='2'&&await form.locator('[name="invoice_positions[1][new_item][name]"]').inputValue()==='Rechnung speichern','explicit native storage read retains human item name and exact current version '+v.tag);await fit(p,p.locator('[data-invoice-native-positions]'),'full native positions '+v.tag);await p.locator('[data-invoice-native-positions]').screenshot({path:f.root+'/invoice-entry-native-'+v.tag+'.png',animations:'disabled'});await submit(p,form,'position_inventory_remove:1');await submit(p,p.locator('[data-invoice-review-form]'),'position_remove:1');form=p.locator('[data-invoice-review-form]');const after=await form.locator('[data-native-position="0"]').evaluate(el=>[...el.querySelectorAll('[name]')].map(n=>[n.name,n.value]));check(canonical(first)===canonical(after),'native edits remove only the chosen other position '+v.tag);
    await form.locator('[name=payment_source]').selectOption('private_advance');await submit(p,form,'refresh');form=p.locator('[data-invoice-review-form]');check(await form.locator('[data-reimbursement-panel]').isVisible(),'native payment selection reveals its required reimbursement fields '+v.tag);await form.locator('[name=reimbursement_contact]').selectOption(data.member);check(await form.locator('[name=reimbursement_contact] option:checked').innerText()==='Rechnung speichern','human reimbursement member is never translated '+v.tag);for(const selector of ['[data-purpose-wrapper]','[data-invoice-accounting]']){const details=form.locator(selector);if(!await details.evaluate(el=>el.open))await details.locator(':scope > summary').click();}await form.locator('[name=classification_area]').selectOption('event');await submit(p,form,'refresh');form=p.locator('[data-invoice-review-form]');check(await form.locator('[data-classification-event]').isVisible()&&!await form.locator('[data-classification-asset]').isVisible(),'native classification reveals only its actual dependent question '+v.tag);
   }else{
    check(await form.locator('[data-position-add]').isVisible(),'JavaScript progressively enables its working position control '+v.tag);await form.locator('[data-position-add]').click();const row=form.locator('[data-position-editor] > fieldset').first();for(const[k,value]of Object.entries({description:'Rechnung speichern',amount:'12,00',quantity:'1',unit_price:'12,00'}))await row.locator('[data-field='+k+']').fill(value);await row.locator('[data-field=tax_rate]').selectOption('0');check((await row.locator('legend').innerText()).startsWith(v.locale==='en'?'Line item':'Artikel'),'dynamic row labels follow the live locale '+v.tag);await form.locator('[data-supplier-create]').click();const dialog=p.locator('dialog.live-upload-review[open]');check(await dialog.locator('h2').innerText()===(v.locale==='en'?'Create new company':'Neue Firma anlegen'),'actual native company dialog follows DE EN '+v.tag);await dialog.locator('[name=name]').fill('Rechnung speichern');await p.keyboard.press('Escape');check(!await dialog.isVisible()&&await form.locator('[name=counterparty]').inputValue()==='Rechnung speichern','native modal cancellation retains the original selected human company '+v.tag);
   }
   form=p.locator('[data-invoice-review-form]');check(JSON.stringify(await versionPairs(form))===JSON.stringify(identity),'all deliberate draft edits retain exact original key file version and completeness field '+v.tag);const original=await pairs(form),csrf=await form.locator('[name=csrf]').inputValue();
   const fifty=await apiFifty(p,c,origin,original,csrf,data.doc),html=await fifty.response.text();const complete=await p.evaluate(html=>{const d=new DOMParser().parseFromString(html,'text/html');return{rows:JSON.parse(d.querySelector('[data-invoice-recognition]')?.dataset.positionDraft||'[]'),nativeRows:d.querySelectorAll('[data-native-position]').length,hasForm:!!d.querySelector('[data-invoice-review-form]')};},html);fs.writeFileSync(f.root+'/invoice-entry-fifty-'+v.tag+'.json',JSON.stringify({status:fifty.response.status(),rows:complete.rows.length,hasForm:complete.hasForm},null,2));check(fifty.response.status()===200&&complete.hasForm&&complete.rows.length===50&&complete.rows[49].description==='0 full fifty 49'&&complete.rows[49].new_item.content_unit==='Stück','all fifty complete position and inventory drafts reach the actual server intact '+v.tag);
   await c.close();profiles++;
   for(const role of['general','reader','finance']){const rc=await context(origin,v.js),rp=await rc.newPage(),token=await login(rp,origin,role,v.locale);roles.push(role+':'+v.tag);let borrowed=original.filter(([k])=>!k.startsWith('invoice_positions[')&&!['positions_reviewed','positions_rounding_reviewed','use_invoice_positions'].includes(k));for(const[k,val]of Object.entries(data.row))borrowed.push(['invoice_positions[0]['+k+']',val]);for(const[k,val]of Object.entries(data.new_item))borrowed.push(['invoice_positions[0][new_item]['+k+']',val]);borrowed.push(['invoice_read','refresh']);await nativePostPage(rp,route(origin,{inbox_doc:data.doc}),borrowed,token);let state=await projection(rp,await rp.content());check(state.state!==null&&state.text.includes('0 original proposed item'),'current '+role+' rights retain the complete own pending inventory data '+v.tag);
    if(role==='finance'){await submit(rp,rp.locator('[data-invoice-draft-inventory-remove]'),'position_inventory_remove:0');check(await rp.locator('[data-invoice-draft-inventory-remove]').count()===0,'cancelled inventory stays cancelled across the next current-rights refusal '+v.tag);await submit(rp,rp.locator('[data-invoice-draft-supplier-clear]'),'supplier_clear');const ff=rp.locator('[data-invoice-review-form]');check(await ff.count()===1&&await ff.locator('[name=counterparty]').inputValue()==='Rechnung speichern'&&await ff.locator('[name=supplier_contact]').count()===0,'finance editor without directory rights deliberately returns to native manual supplier entry '+v.tag);check(await ff.locator('[data-inventory-create]').count()===0,'current finance-only role gets no new inventory creation controls '+v.tag);}else{check(state.forms===0&&!state.confirmation,'current '+role+' cannot acquire an executable write confirmation '+v.tag);if(role==='general')check(state.originalLinks===0&&!state.text.includes('0 Original no-JS invoice'),'lost finance access discloses no private original '+v.tag);}await rc.close();}
  }
  const origin=f.origins.limited,c=await context(origin,false),p=await c.newPage();const csrf=await login(p,origin,'admin','en');await go(p,route(origin,{inbox_doc:data.doc}));const form=p.locator('[data-invoice-review-form]'),rows=await pairs(form);const fifty=await apiFifty(p,c,origin,rows,csrf,data.doc),state=await projection(p,await fifty.response.text());check(fifty.response.status()===422&&state.state==='incomplete'&&state.forms===0&&!state.confirmation,'actual deliberately limited PHP request never turns a truncated readonly form into an expense');const raw=[...fifty.wire].filter(([k])=>!['invoice_read','csrf'].includes(k));const refused=await c.request.post(route(origin,{inbox_doc:data.doc}),{headers:{'content-type':'application/x-www-form-urlencoded'},data:new URLSearchParams([['csrf',csrf],...raw]).toString()}),saveState=await projection(p,await refused.text());check(refused.status()===422&&saveState.state==='incomplete'&&!saveState.confirmation,'actual fresh-save intent with a missing final marker is refused before financial creation');await c.close();
  fs.writeFileSync(f.root+'/invoice-entry-diagnostics.json',JSON.stringify({errors,assets,external,unexpectedPosts,unexpectedRequests,accountingReads,profiles,roles},null,2)+'\n');check(!errors.length&&!assets.length&&!external&&!unexpectedPosts,'complete actual invoice entry variants have no unexpected script asset external or business failures');fs.writeFileSync(f.root+'/invoice-entry-results.json',JSON.stringify({checks,complete_profiles:profiles,roles,font_views:fonts,financial_writes:0,external_requests:external,unexpected_business_posts:unexpectedPosts,javascript_errors:errors.length,asset_failures:assets.length},null,2)+'\n');
 }
}catch(error){console.error(error.stack||String(error));if(active&&!active.isClosed())fs.writeFileSync(f.root+'/invoice-entry-failure.json',JSON.stringify({error:String(error),url:active.url(),html:await active.content().catch(()=>''),errors,assets},null,2)+'\n');throw error;}finally{await browser.close();}
