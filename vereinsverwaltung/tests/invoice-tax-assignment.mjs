// Synthetic browser fixture for asynchronous history, manual edits and deduction choices.
// No HTTP requests, files, sessions or actual invoice writes.
import {execFileSync} from 'node:child_process';
const definitions=JSON.parse(execFileSync('php',['-r',String.raw`
 require 'src/bootstrap.php';
 $prefs=Kulturhus\Verein\FinancePreferences::defaults();
 $prefs['invoice_rules']=[['term'=>'Testartikel','account'=>'68150','sphere'=>'4'],['term'=>'Miete Testartikel','account'=>'68350','sphere'=>'3']];
 echo json_encode(Kulturhus\Verein\InvoiceLineRules::definitions($prefs),JSON_THROW_ON_ERROR);
`],{cwd:fileURLToPath(new URL('../',import.meta.url)),encoding:'utf8'}));
import assert from 'node:assert/strict';
import {fileURLToPath} from 'node:url';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});
try{
 const page=await browser.newPage();
 const errors=[];
 page.setDefaultTimeout(5000);
 page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',route=>{errors.push('unexpected request');return route.abort();});
 await page.setContent(`<form>
  <input name="csrf" value="synthetic"><input name="supplier_contact" value="synthetic">
  <input name="category" value="general"><input name="purpose" value="general">
  <input name="payment_source" value="none"><input data-invoice-recipient value="club">
  <input name="document_date" value="2026-01-03"><label><input name="amount" value="11,90"></label>
  <input name="positions_tax_total">
  <section data-invoice-recognition data-accounting-url="local" data-doc="synthetic"
   data-accounting-options='{"sphere":{"1":"Ideell","3":"Zweckbetrieb"},"account":{"68150":"Büro","06300":"Inventar"},"booking_key":{"8":"8","9":"9"}}'>
   <p data-recognition-status></p><div data-recognition-fields></div>
   <details open><button type="button" data-position-adopt></button><button type="button" data-position-add>+</button>
    <div data-recognition-lines></div><div data-position-editor></div>
    <input type="checkbox" data-positions-enabled><input type="checkbox" data-positions-reviewed>
    <div data-position-sum></div><label data-tax-rounding-label><input type="checkbox" data-tax-rounding><span data-tax-rounding-text></span></label>
   </details>
  </section>
  <section data-invoice-classification data-allocation-rules='{"club":{"title":"Büro","sphere":"1","account":"68150","category":"general"}}'>
   <input data-classification-area value="club"><div data-classification-event><input data-classification-event-kind></div>
   <div data-classification-asset><input data-classification-asset-kind></div>
   <select data-classification-input-tax><option value="unknown">?</option><option value="deductible">Yes</option><option value="none">No</option></select>
   <input data-classification-vat-rate value="19"><input data-classification-special value="none"><p data-classification-status></p>
  </section></form>`);
 await page.evaluate(data=>{
  const wizard=document.querySelector('[data-invoice-classification]'),box=document.querySelector('[data-invoice-recognition]');
  wizard.dataset.lineRules=JSON.stringify(data);
  const options=JSON.parse(box.dataset.accountingOptions);
  options.catalog_year=2026;
  options.sphere['4']='Wirtschaftlicher Geschäftsbetrieb';
  wizard.dataset.sphereLabels=JSON.stringify(options.sphere);
  Object.assign(options.account,{'68350':'Miete','64700':'Reparatur','63100':'Raummiete'});
  box.dataset.accountingOptions=JSON.stringify(options);
  window.KulturhusInvoiceEntryText=(_,text,values={})=>text.replace(/\{(\w+)\}/g,(_,key)=>values[key]);
  window.reads=[];
  window.KulturhusPage={register:(_,fn)=>fn({cleanup:()=>{},timeout:setTimeout,fetch:async(url,{body})=>{
   window.reads.push([url,body.get('activity'),JSON.parse(body.get('positions'))]);
   if(window.reads.length===1)await new Promise(resolve=>window.release=resolve);
   return {ok:true,json:async()=>({suggestions:[{sphere:'3',account:'06300',booking_key:''}]})};
  }})};
 },definitions);
 for(const script of ['invoice-recognition','invoice-classification']){
  await page.addScriptTag({path:fileURLToPath(new URL('../public/'+script+'.js',import.meta.url))});
 }
 const status=page.locator('[data-classification-status]');
 const deduction=page.locator('[data-classification-input-tax]');
 assert.match(await status.innerText(),/SKR42-Konto wird eingetragen/);
 assert.match(await status.innerText(),/Fragen Sie die Kassenführung/);
 await deduction.selectOption('deductible');
 assert.match(await status.innerText(),/Buchungsschlüssel für die Vorsteuer wird automatisch ergänzt/);
 await deduction.selectOption('none');
 assert.match(await status.innerText(),/kein Buchungsschlüssel nötig/);
 await deduction.selectOption('unknown');
 const field=key=>page.locator('[data-field='+key+']');
 const choice=page.locator('[data-line-activity]');
 const history=page.locator('[data-history-choice]');
 await page.locator('[data-position-add]').click();
 await field('description').fill('Papier');await field('amount').fill('11,90');await field('tax_rate').selectOption('19');
 await page.waitForFunction(()=>window.release!==undefined);
 await field('description').fill('Bühne');
 await page.evaluate(()=>window.release());
 await history.waitFor();
 assert.deepEqual(await page.evaluate(()=>window.reads.map(([url,activity,rows])=>[url,activity,rows[0].description])),
  [['local','club','Papier'],['local','club','Bühne']]);
 assert.equal(await field('account').inputValue(),'');
 await history.click();
 assert.equal(await field('account').inputValue(),'06300');
 assert.equal(await field('sphere').inputValue(),'3');
 assert.equal(await field('booking_key').inputValue(),'');
 assert.equal(await field('input_tax').inputValue(),'unknown');
 await choice.selectOption('club');
 await field('input_tax').selectOption('deductible');
 assert.equal(await field('booking_key').inputValue(),'9');
 await field('tax_rate').selectOption('7');
 assert.equal(await field('booking_key').inputValue(),'8');
 await field('input_tax').selectOption('none');
 assert.equal(await field('booking_key').inputValue(),'');
 assert.equal(await field('tax_rate').inputValue(),'7');
 await page.evaluate(()=>{
  const change=(selector,value)=>{const e=document.querySelector(selector);e.value=value;e.dispatchEvent(new Event('change',{bubbles:true}));};
  change('[name=payment_source]','private_advance');change('[data-invoice-recipient]','member');
 });
 const deductible=page.locator('[data-classification-input-tax] option[value=deductible]');
 assert.equal(await deductible.isDisabled(),true);
 await page.evaluate(()=>{const e=document.querySelector('[data-invoice-recipient]');e.value='club';e.dispatchEvent(new Event('change',{bubbles:true}));});
 assert.equal(await deductible.isDisabled(),false);
 assert.equal(await field('tax_rate').inputValue(),'7');
 assert.equal(await field('account').inputValue(),'68150');
 await page.locator('[name=supplier_contact]').fill('');
 const add=page.locator('[data-position-add]');
 await add.click();
 const row=page.locator('[data-position-editor] > fieldset').last();
 const line=key=>row.locator('[data-field='+key+']');
 const hint=row.locator('[data-line-suggestion]'),apply=hint.locator('[data-accept-line]'),sphere=hint.locator('[data-line-sphere]');
 const description=async value=>line('description').fill(value);
 for(const text of ['Unklar','Briefmarken','Montage Podest','Hülle für Mikrofon','Gutschrift Podest','Podest und Kopierpapier']){
  await description(text);assert.equal(await hint.isHidden(),true,text);
 }
 await description('Miete für Bühne');
 assert.match(await hint.innerText(),/Miete/);
 await description('Reparatur Mischpult');
 assert.match(await hint.innerText(),/Reparatur/);
 await description('Raummiete');
 assert.equal(await sphere.inputValue(),'');
 assert.equal(await apply.isDisabled(),true);
 await description('Podestbeine für Bühnenpodest');
 assert.match(await hint.innerText(),/Inventar/);
 assert.equal(await sphere.inputValue(),'3');
 await description('Miete Testartikel 3 Tage');
 assert.match(await hint.innerText(),/Miete/);assert.equal(await sphere.inputValue(),'3');
 await description('Testartikel 0123');
 assert.match(await hint.innerText(),/Vorschlag Ihres Vereins/);
 assert.equal(await sphere.inputValue(),'4');
 assert.equal(await line('account').inputValue(),'');
 await line('tax_rate').selectOption('19');
 await line('input_tax').selectOption('deductible');
 await sphere.selectOption('1');await apply.click();
 assert.equal(await line('account').inputValue(),'68150');
 assert.equal(await line('sphere').inputValue(),'1');
 assert.equal(await line('booking_key').inputValue(),'9');
 await row.locator('.invoice-position-accounting > summary').click();
 await line('account').selectOption('06300');await line('booking_key').selectOption('8');
 await line('tax_rate').selectOption('7');await description('Kopierpapier');
 assert.equal(await hint.isHidden(),true);
 assert.equal(await line('account').inputValue(),'06300');
 assert.equal(await line('booking_key').inputValue(),'8');
 assert.equal(await field('account').first().inputValue(),'68150');
 await add.click();
 await description('Kopierpapier');
 await hint.getByText('Selbst zuordnen').click();
 assert.equal(await line('sphere').isVisible(),true);assert.equal(await line('account').inputValue(),'');
 await add.click();await description('Kopierpapier');
 await hint.getByText('Später prüfen').click();
 assert.equal(await hint.isHidden(),true);assert.equal(await line('account').inputValue(),'');
 await add.click();
 await page.locator('[name=document_date]').fill('2020-01-03');await description('Laptop');
 assert.equal(await hint.isHidden(),true);
 // Exercise every shipped phrase in the browser with the same club definitions as PHP.
 const results=await page.evaluate(groups=>{
  const box=document.querySelector('[data-invoice-recognition]'),options=JSON.parse(box.dataset.accountingOptions);
  for(const group of groups)options.account[group.account]=group.account;
  box.dataset.accountingOptions=JSON.stringify(options);
  document.querySelector('[name=document_date]').value='2026-01-03';
  const item=document.querySelector('[data-position-editor] > fieldset:last-child');
  const input=item.querySelector('[data-field=description]'),offer=item.querySelector('[data-line-suggestion]');
  let checked=0;
  const failures=[];
  for(const group of groups)for(const term of group.terms){
   input.value=term;input.dispatchEvent(new Event('input',{bubbles:true}));
   if(offer.hidden||offer.querySelector('p')?.textContent!==group.account
    ||offer.querySelector('[data-line-sphere]')?.value!==group.sphere||item.querySelector('[data-field=account]').value)failures.push(term);
   checked++;
  }
  return {failures,checked};
 },definitions.groups);
 assert.deepEqual(results.failures,[]);
 assert.deepEqual(errors,[]);
 console.log('PASS '+results.checked+' invoice terms, custom rules, manual corrections, delayed history, VAT keys and payment changes');
}finally{await browser.close();}
