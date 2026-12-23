// Test the shipped client with synthetic recognition results and no HTTP transport.
import assert from 'node:assert/strict';
import {fileURLToPath} from 'node:url';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});
try{
 for(const simple of [true,false])for(const scenario of ['later','selected','posted','duplicate','manual','unknown','create','failed','spelling','conflict','postcode','cached','missing','credit','currency']){
  const selected=scenario==='selected';
  const skip=selected||['posted','cached','missing'].includes(scenario);
  const page=await browser.newPage();
  page.setDefaultTimeout(4500);
  const errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',route=>{errors.push('unexpected HTTP request');return route.abort();});
  await page.setContent(`<form>
   <div data-invoice-supplier data-options-url="https://example.invalid/?invoice_supplier_options=1"><select name="supplier_contact">
    <option value=""></option><option value="old" data-version="1" data-name="Old" ${selected?'selected':''}>Old</option>
    ${scenario==='duplicate'?'<option value="new" data-name="Test &amp; Co GmbH" data-version="2">Test</option>':''}
   </select><input name="supplier_version" value="${selected?1:0}"><div data-supplier-status></div><p data-supplier-bank-status></p>
    ${scenario==='create'?'<button type="button" data-supplier-create hidden>Neue Firma</button>':''}</div>
   <input name="counterparty" value="${selected?'Old':''}">
   <input name="document_date"><input name="supplier_reference">
   <label><input name="amount"></label><input name="positions_tax_total">
   <section data-invoice-recognition data-posted="${scenario==='posted'?1:0}" ${simple?'data-simple-invoice':''}>
    <p data-recognition-status></p><div data-recognition-fields></div>
    <details><button type="button" data-position-adopt></button><button type="button" data-position-add></button>
    <div data-recognition-lines></div><div data-position-editor></div>
    <input type="checkbox" data-positions-enabled><input type="checkbox" data-positions-reviewed>
    <div data-position-sum></div><label data-tax-rounding-label><input type="checkbox" data-tax-rounding><span data-tax-rounding-text></span></label>
    </details>
   </section>
  </form>`);
  await page.evaluate(scenario=>{
   window.KulturhusInvoiceEntryText=(_,text)=>text;
   window.lookups=[];
   if(scenario==='cached')document.querySelector('[data-invoice-supplier]').dataset.issuerMatches=JSON.stringify({
    issuer:'Test & Co GmbH',total:1,suppliers:[{id:'new',name:'Test & Co GmbH',version:2,iban:''}]
   });
   window.KulturhusPage={register:(_,fn)=>fn({cleanup:()=>{},timeout:setTimeout,fetch:async url=>{
    const params=new URL(url).searchParams;
    window.lookups.push([params.get('q'),params.get('exact'),params.get('page')]);
    if(scenario==='manual')await new Promise(resolve=>window.release=resolve);
    if(scenario==='failed')throw Error('offline');
    const company={id:'new',name:scenario==='spelling'?'Test&Co GmbH':'Test & Co GmbH',version:2,
     iban:scenario==='conflict'?'DE89370400440532013000':'',bic:'',address:scenario==='postcode'?'Weg 1, 54321 Testort':'Weg 1'};
    const suppliers=['unknown','create'].includes(scenario)?[]:scenario==='duplicate'?[company,{...company,id:'second',version:3,address:'Papierweg 8'}]:[company];
    return {ok:true,json:async()=>({issuer:params.get('q'),suppliers,total:suppliers.length})};
   }})};
   document.querySelector('section').dataset.seed=JSON.stringify({
    state:'ready',fields:{Rechnungssteller:scenario==='missing'?'':'Test & Co GmbH',IBAN:scenario==='conflict'?'DE12500105170648489890':'','Anschrift Rechnungssteller':'Papierweg 8\n12345 Testort',Rechnungsnummer:'000077',Rechnungsdatum:'2025-01-03',
      'Rechnungsbetrag brutto':'10.71',Umsatzsteuerbetrag:'1.71',Belegart:scenario==='credit'?'Gutschrift':'Rechnung',Währung:scenario==='currency'?'':'EUR'},
    items:[{line_amount:'11.90',original_line:'Testfarbe 11,90'},{line_amount:'-1.19',original_line:'Rabatt -1,19'}]
   });
  },scenario);
  // Both script orders occur with asynchronous navigation and deferred scripts.
  const scripts=['invoice-recognition','invoice-supplier'];
  if(simple)scripts.reverse();
  for(const name of scripts)await page.addScriptTag({path:fileURLToPath(new URL('../public/'+name+'.js',import.meta.url))});
  const select=page.locator('[name=supplier_contact]');
  assert.deepEqual(await page.evaluate(()=>window.lookups),skip?[]:[['Test & Co GmbH','1','1']],scenario+' simple='+simple);
  if(scenario==='manual'){
   await select.selectOption('old');
   await page.evaluate(()=>window.release());
  }
  const auto=['later','cached','spelling','credit','currency'].includes(scenario);
  if(auto){
   await page.waitForFunction(()=>document.querySelector('[name=supplier_contact]').value==='new');
   assert.equal(await page.locator('[name=supplier_version]').inputValue(),'2');
   assert.equal(await page.locator('[name=counterparty]').inputValue(),scenario==='spelling'?'Test&Co GmbH':'Test & Co GmbH');
  }else if(scenario==='create'){
   const dialog=page.locator('dialog.live-upload-review[open]');
   {
    await page.waitForFunction(()=>document.querySelector('[data-supplier-create]').textContent==='Lieferant aus Rechnung anlegen');
    assert.equal(await dialog.count(),0);
    await page.locator('[data-supplier-create]').click();
   }
   await dialog.waitFor();
   assert.equal(await dialog.locator('[name=name]').inputValue(),'Test & Co GmbH');
   assert.equal(await dialog.locator('[name=address]').inputValue(),'Papierweg 8\n12345 Testort');
   assert.equal(await dialog.locator('[name=iban]').inputValue(),'');
   await dialog.locator('[data-create-cancel]').click();
   assert.equal(await dialog.count(),0);
   assert.equal(await page.evaluate(()=>window.lookups.length),1);
  }else if(!skip&&scenario!=='manual'){
   const message={duplicate:'Mehrere Firmen',unknown:'Keine passende Firma',failed:'nicht verfügbar',conflict:'Die IBAN weicht',postcode:'Die Postleitzahlen'}[scenario];
   await page.waitForFunction(msg=>document.querySelector('[data-supplier-status]').textContent.includes(msg),message);
  }
  assert.equal(await select.inputValue(),auto?'new':selected||scenario==='manual'?'old':'',scenario);
  assert.deepEqual(errors,[]);
  if(['duplicate','conflict','postcode'].includes(scenario)){
   const choices=page.locator('[data-supplier-suggestions] button');
   const duplicate=scenario==='duplicate';
   assert.equal(await choices.count(),duplicate?2:1);
   if(duplicate)assert.match(await choices.last().innerText(),/Papierweg 8/);
   await choices.last().click();
   assert.equal(await select.inputValue(),duplicate?'second':'new');
   assert.equal(await page.locator('[name=supplier_version]').inputValue(),duplicate?'3':'2');
   assert.equal(await choices.count(),0);
   if(scenario==='conflict')assert.match(await page.locator('[data-supplier-bank-status]').innerText(),/vor einer Zahlung/);
  }
  if(scenario==='missing')assert.match(await page.locator('[data-recognition-fields]').innerText(),/Keine Firma erkannt/);
  else assert.equal(await page.locator('[data-recognized-issuer]').innerText(),'Erkannter Lieferant: Test & Co GmbH');
  assert.equal(await page.locator('[name=supplier_reference]').inputValue(),scenario==='posted'?'':'000077');
  assert.equal(await page.locator('[name=amount]').inputValue(),['credit','currency','posted'].includes(scenario)?'':'10,71');
  if(scenario==='credit')assert.match(await page.locator('[data-recognition-status]').innerText(),/Gutschrift/);
  if(scenario==='currency')assert.match(await page.locator('[data-recognition-status]').innerText(),/Rechnung in Euro/);
  if(selected)assert.equal(await page.locator('[name=counterparty]').inputValue(),'Old');
  if(!simple){
   assert.match(await page.locator('[data-recognition-fields]').innerText(),/Rabatt -1,19/);
   assert.equal(await page.locator('[data-position-adopt]').evaluate(b=>b.hidden),true);
   assert.equal(await page.locator('[data-position-editor] > *').count(),0);
  }
  assert.deepEqual(errors,[]);
  await page.close();
 }
 console.log('PASS 30 cases across both forms including supplier outside visible page, duplicate, retained edits, failed lookup and signed discount');
}finally{await browser.close();}
