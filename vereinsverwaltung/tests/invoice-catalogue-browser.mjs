import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(0,'utf8'));const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,posts=0,rejected=0,states=0;const check=(ok,label)=>{if(!ok)throw new Error(label);checks++;};
const url=(extra={})=>f.origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'finance',tab:'outgoing',...extra});
async function client(js,role='admin'){const c=await browser.newContext({viewport:{width:390,height:1000},hasTouch:true,javaScriptEnabled:js});await c.route('**/*',r=>new URL(r.request().url()).origin===f.origin?r.continue():r.abort('blockedbyclient'));const p=await c.newPage();p.on('request',r=>{if(r.method()==='POST')posts++;});p.on('dialog',d=>d.type()==='beforeunload'?d.accept():d.dismiss());await p.goto(f.origin+'/own-test-enter?role='+role);return{c,p};}
try{
 for(const[i,js]of[true,false].entries()){
  const{c,p}=await client(js);const errors=[];p.on('pageerror',e=>errors.push(e.message));await p.goto(url({invoices_q:'Own catalogue buyer',inv_status:'draft'}));
  check(await p.locator('[data-invoice-summary]').count()===6&&(await p.locator('[data-outgoinginvoice-catalogue]').innerText()).includes('503'),'actual original invoice UI counts five-hundred-three drafts and renders six summaries');
  for(const width of[320,390,820])for(const scale of[1,2]){await p.setViewportSize({width,height:1000});await p.evaluate(scale=>document.documentElement.style.fontSize=scale===2?'200%':'',scale);states++;check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'actual invoice catalogue fits phone/tablet and doubled font '+js+'/'+width+'/'+scale);check((await p.locator('[data-invoice-summary] a').first().boundingBox()).height>=44,'actual invoice opening control retains forty-four-pixel touch height');}
  await p.setViewportSize({width:390,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='');await Promise.all([p.waitForURL(u=>u.searchParams.get('invoices_page')==='84'),p.locator('.manager-pager button[name=invoices_page][value="84"]').first().tap()]);await p.waitForFunction(()=>new URL(location.href).searchParams.get('invoices_page')==='84'&&document.querySelectorAll('[data-invoice-summary]').length===5);check(await p.locator('[data-invoice-summary]').count()===5,'actual direct invoice page eighty-four exposes the last five original drafts');
  await Promise.all([p.waitForURL(u=>u.searchParams.has('invoice')),p.locator('[data-invoice-summary] a').last().tap()]);await p.waitForFunction(()=>!!document.querySelector('[data-outgoinginvoice-summary]'));const back=p.getByRole('link',{name:'← Ausgangsrechnungen',exact:true});check((await back.getAttribute('href')).includes('invoices_page=84')&&(await back.getAttribute('href')).includes('invoices_q='),'actual selected invoice retains original search, state and page in return link');check(!await p.locator('[data-outgoinginvoice-catalogue]').count(),'selected original invoice opens without a long background catalogue');await Promise.all([p.waitForURL(u=>!u.searchParams.has('invoice')),back.tap()]);await p.waitForFunction(()=>new URL(location.href).searchParams.get('invoices_page')==='84'&&document.querySelectorAll('[data-invoice-summary]').length===5);check(await p.locator('[data-invoice-summary]').count()===5,'actual invoice return reopens the exact last short search page');
  let search=p.locator('form:has(input.form-control[name=invoices_q])');await search.locator('[name=invoices_q]').fill('OWN-BUYER-502@EXAMPLE.INVALID');await Promise.all([p.waitForURL(u=>u.searchParams.get('invoices_q')==='OWN-BUYER-502@EXAMPLE.INVALID'),search.getByRole('button',{name:'Ganze Rechnungssuche öffnen',exact:true}).tap()]);await p.waitForFunction(()=>document.querySelectorAll('[data-invoice-summary]').length===1);check((await p.locator('[data-invoice-summary]').innerText()).includes('0502'),'actual case-independent buyer email search finds a draft beyond five hundred');check((new URL(p.url()).searchParams.get('invoices_page')??'1')==='1'&&(await p.locator('[data-outgoinginvoice-catalogue]').innerText()).includes('Seite 1 von 1'),'new invoice search starts at first current page');
  search=p.locator('form:has(input.form-control[name=invoices_q])');await search.locator('[name=invoices_q]').fill('%_!');await Promise.all([p.waitForURL(u=>u.searchParams.get('invoices_q')==='%_!'),search.getByRole('button',{name:'Ganze Rechnungssuche öffnen',exact:true}).tap()]);await p.waitForFunction(()=>document.querySelectorAll('[data-invoice-summary]').length===1);await p.locator('[data-invoice-summary]').filter({hasText:'ä🙂'}).waitFor();check((await p.locator('[data-invoice-summary]').innerText()).includes('ä🙂'),'actual literal wildcard-like invoice search retains original Unicode description');
  await p.goto(url({inv_status:'reviewed'}));check(await p.locator('[data-invoice-summary]').count()===1&&(await p.locator('[data-invoice-summary]').innerText()).includes('Own original reviewed'),'actual reviewed invoice remains separately discoverable');await p.goto(url({inv_kind:'cancellation'}));check(await p.locator('[data-invoice-summary]').count()===1&&(await p.locator('[data-invoice-summary]').innerText()).includes('Storno'),'actual cancellation is visibly distinct from an invoice');
  await p.goto(url({invoices_q:f.data.number}));check(await p.locator('[data-invoice-summary]').count()===1&&(await p.locator('[data-invoice-summary]').innerText()).includes(f.data.number),'actual issued original can be found by its genuine allocated number');
  const context={invoice:f.data.edits[i],invoices_q:'Own actual browser',inv_status:'draft',invoices_page:'2'};
  const retainsContext=()=>Object.entries(context).every(([key,value])=>new URL(p.url()).searchParams.get(key)===value);
  const note='Own actual changed human invoice note ä🙂';
  const form=p.locator('[data-outgoinginvoice-form]');
  const save=form.getByRole('button',{name:'Ganzen Entwurf speichern',exact:true});
  const submit=async button=>{
   const [response]=await Promise.all([p.waitForResponse(r=>r.request().method()==='POST'&&r.url().startsWith(f.origin+'/vereinsverwaltung/')),p.waitForEvent('domcontentloaded'),button.tap()]);
   return response.status();
  };
  await p.goto(url({...context,outgoinginvoice_edit:'1'}));
  await form.locator('[name="data[note]"]').fill(note);
  const post=await form.evaluate(n=>Object.fromEntries(new FormData(n)));
  const response=await c.request.post(url({...context,invoice:f.data.foreign}),{form:{...post,invoice:f.data.foreign,outgoinginvoice_intent:'save'}});
  const html=await response.text();rejected++;
  check(response.status()===404&&html.includes('Ausgangsrechnung nicht verfügbar')&&!html.includes('Own foreign original buyer'),'foreign invoice remains inaccessible even with a real draft identifier');
  const version=form.locator('[name=outgoinginvoice_version]');
  await version.evaluate(n=>n.value='0');
  check(await submit(save)===409&&(await p.locator('main').innerText()).includes('Rechnungsstand inzwischen geändert')&&await version.inputValue()==='0','stale save reports a conflict and preserves the submitted zero version');rejected++;
  check(await form.locator('[name="data[note]"]').inputValue()===note&&await form.locator('[name="data[buyer_street]"]').inputValue()==='Own original buyer street 2'&&retainsContext(),'failed save keeps the complete note, buyer address and return context');
  check(await submit(p.locator('[data-outgoinginvoice-recover] button[value=current]'))===200&&await version.inputValue()==='1'&&await form.locator('[name="data[note]"]').inputValue()===note,'deliberate refresh preserves unsaved changes at the current version');
  check(await submit(save)===303&&retainsContext()&&await p.locator('[data-outgoinginvoice-receipt]').count()===1,'successful save redirects to its own confirmation with the same list context');
  const original=await c.request.get(new URL(await p.locator('[data-outgoinginvoice-download]').getAttribute('href'),p.url()).href);
  const receipt=await original.json();
  check(original.status()===200&&receipt.result.id===context.invoice&&receipt.result.version===2&&receipt.result.data.note===note&&receipt.request_key===new URL(p.url()).searchParams.get('outgoinginvoice_receipt'),'the original personal receipt confirms the exact invoice, next version and note');
  const edit=p.locator('[data-outgoinginvoice-saved] a[href*="outgoinginvoice_edit="]');
  await Promise.all([p.waitForURL(u=>u.searchParams.get('outgoinginvoice_edit')==='1'),edit.tap()]);
  check(await version.inputValue()==='2'&&await form.locator('[name="data[note]"]').inputValue()===note&&retainsContext(),'reopening the saved invoice displays its exact note and current version');
  for(const width of[320,820]){
   await p.setViewportSize({width,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='200%');states++;
   check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'populated invoice form fits phone and tablet with doubled font');
   check((await save.boundingBox()).height>=44,'save button retains its touch target');
  }
  await p.setViewportSize({width:390,height:1000});await p.goto(url({invoice:f.data.issued}));
  await Promise.all([p.waitForURL(u=>u.searchParams.get('outgoingcorrection_new')==='1'),p.locator('a[href*="outgoingcorrection_new="]').tap()]);
  const correction=p.locator('[data-outgoingcorrection-form]');
  const fields={kind:'credit',date:'2025-12-03',amount:'44,50',reason:'Own exact failed correction ä🙂'};
  const key=correction.locator('[name=outgoingcorrection_key]'),before=await key.inputValue();
  await correction.locator('[name=outgoingcorrection_version]').evaluate(n=>n.value='0');
  for(const [field,value] of Object.entries(fields)){
   const control=correction.locator('[name="data['+field+']"]');
   if(field==='kind')await control.selectOption(value);else await control.fill(value);
  }
  const status=await submit(correction.locator('button[value=preview]'));rejected++;
  check(status===409&&await correction.locator('[name=outgoingcorrection_version]').inputValue()==='0'&&before.length===32&&await key.inputValue()===before,'failed issued correction preserves the original version and operation key');
  check(await correction.isVisible()&&await correction.evaluate((n,expected)=>Object.entries(expected).every(([field,value])=>n.elements.namedItem('data['+field+']').value===value),fields),'failed correction stays open with the original kind, date, amount and reason');
  check(errors.length===0,'invoice navigation and editing report no page errors');await c.close();
 }
 const{c,p}=await client(true,'reader');await p.goto(url());
 check(await p.locator('[data-invoice-summary]').count()===6&&!await p.locator('a[href*="new_invoice="]').count(),'reader sees six summaries without creation controls');
 await p.goto(url({invoice:f.data.issued}));
 check(!await p.locator('a[href*="outgoingcorrection_new="],[data-outgoingcorrection-form]').count()&&await p.getByRole('button',{name:'PDF vollständig ansehen',exact:true}).isVisible(),'read-only original retains PDF access without financial correction');await c.close();
 console.log(JSON.stringify({browser_checks:checks,actual_form_posts:posts,rejected_http_forms:rejected,viewport_states:states,external_actions:0}));
}finally{await browser.close();}
