const {chromium}=require('playwright'),assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({channel:'msedge',headless:true});
 try {
  const page=await browser.newPage();page.setDefaultTimeout(4500);
  const errors=[];page.on('pageerror',err=>errors.push(err.message));
  await page.setContent('<form><input name="counterparty" type="hidden"><input name="amount" value="10.99"><div data-invoice-supplier data-options-url="https://example.invalid/options"><fieldset data-invoice-choice="company"><input type="search"><button value="choice_company_search">Suchen</button><p role="status"></p><div class="invoice-draft-controls"><input type="number" value="1"></div><p>Hinweis</p></fieldset><select name="supplier_contact"><option value="">Bitte auswählen</option></select><input name="supplier_version" type="hidden"><p data-supplier-bank-status></p><p data-supplier-status></p></div></form>');
  await page.evaluate(()=>{
   window.KulturhusInvoiceEntryText=(_,msg)=>msg;
   window.KulturhusPage={register:(_,fn)=>fn({cleanup:()=>{},fetch:async url=>{
    const term=new URL(url).searchParams.get('q');
    if(term==='error')throw new Error('test');
    const suppliers=term==='Sample'?[{id:'choice',name:'Sample Organisation',version:7}]:[];
    return {ok:true,json:async()=>({total:suppliers.length,pages:1,suppliers})};
   }})};
  });
  await page.addScriptTag({path:'vereinsverwaltung/public/invoice-supplier.js'});
  const search=page.locator('input[type=search]');
  await search.fill('Sample');await page.getByText('Sample Organisation',{exact:true}).click();
  assert.equal(await page.locator('select').inputValue(),'choice');assert.equal(await page.locator('[name=supplier_version]').inputValue(),'7');
  assert.equal(await page.locator('[name=counterparty]').inputValue(),'Sample Organisation');
  await search.fill('unknown');await search.press('Enter');await page.getByText(/Keine Firma gefunden/).waitFor();
  await search.fill('error');await page.getByText('Suchen',{exact:true}).click();await page.getByText(/Firmensuche fehlgeschlagen/).waitFor();
  assert.equal(await page.locator('select').inputValue(),'choice');assert.equal(await page.locator('[name=amount]').inputValue(),'10.99');assert.deepEqual(errors,[]);
  console.log('PASS supplier search, selection, no result, failed search, retained draft');
 }finally{await browser.close();}
})().catch(err=>{console.error(err.message);process.exitCode=1;});
