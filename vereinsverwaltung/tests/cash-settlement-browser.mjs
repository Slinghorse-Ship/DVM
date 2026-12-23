import fs from 'node:fs';
import {spawnSync} from 'node:child_process';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const fixture=JSON.parse(fs.readFileSync(process.argv[2]));
const origin=fixture.origins.front,base=origin+'/vereinsverwaltung/?view=finance&tab=bank';
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});
try{
 const page=await browser.newPage({viewport:{width:390,height:900},hasTouch:true,serviceWorkers:'block'});
 const errors=[];
 page.setDefaultTimeout(12000);
 page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',r=>{
  if(new URL(r.request().url()).origin===origin)return r.continue();
  errors.push('external request');return r.abort();
 });
 await page.goto(origin+'/login');await page.locator('[name=email]').fill(fixture.accounts.admin.email);
 await page.locator('[name=password]').fill(fixture.password);
 await page.getByRole('button',{name:'Anmelden und Vereinsmanager öffnen',exact:true}).click();
 await page.waitForURL(url=>url.pathname==='/vereinsverwaltung/');
 const id=fixture.data.withdrawal;
 await page.goto(base+'&bank_q=Bargeldabhebung&bank_from=2025-01-01&bank_to=2025-12-31');
 const source=page.locator('[data-bank-transaction="'+id+'"]');
 await source.getByText('Bargeld aufteilen').waitFor();console.log('PASS direct journal shortcut');
 await source.getByText('Zuordnen',{exact:true}).click();
 await page.getByText('Abhebung auf mehrere Barbelege aufteilen').click();
 const root=page.locator('[data-cash-settlement]'),rows=root.locator('[data-expenses] fieldset');
 await rows.first().waitFor();console.log('PASS real settlement view');
 assert.equal(await root.locator('[name=withdrawal]').inputValue(),id);
 assert.equal(await root.locator('[name=advance]').inputValue(),'1000,00');
 await root.locator('[name=holder]').fill('Kasse Test');
 await root.locator('[data-occasion]').fill('Sommerfest Test');
 await root.locator('[data-bundle]').click();assert.equal(await rows.count(),3);
 const input=(i,k)=>rows.nth(i).locator('[data-key='+k+']');
 for(const [i,value]of ['100','500','300'].entries()){
  assert.equal(await input(i,'event').inputValue(),'Sommerfest Test');
  await input(i,'amount').fill(value);
  assert.equal(await input(i,'contact').inputValue(),'once');
  if(i===1)await input(i,'contact').selectOption('organisation');
  await input(i,'name').fill(['Test Saal','Test Band','Test Küche'][i]);
  if(i===1)await input(i,'address').fill('Testweg 1');
  if(i!==1){
   await input(i,'receipt').fill('Test-'+i);
   await input(i,'tax').selectOption(i===0?'19':'7');
  }
 }
 assert.equal(await input(1,'proof').inputValue(),'signed');
 assert.equal(await input(1,'tax').isDisabled(),true);
 await input(1,'legalName').fill('Test Musiker');
 await input(1,'place').fill('Teststadt');
 await input(1,'sphere').selectOption('3');
 assert.equal(await input(1,'account').inputValue(),'59000');
 await input(0,'sphere').selectOption('1');assert.equal(await input(0,'account').inputValue(),'63100');
 await input(2,'description').fill('Verpflegung der Helfer');
 assert.equal(await input(2,'sphere').inputValue(),'');
 await page.evaluate(()=>{window.print=()=>{window.paper=document.querySelector('#cash-print-page').cloneNode(true);};});
 await rows.nth(1).locator('[data-print]').click();
 await page.emulateMedia({media:'print'});
 const print=await page.evaluate(()=>{document.body.append(window.paper);return window.paper.innerText;});
 const printed=await page.pdf({format:'A4'});
 assert.equal(printed.subarray(0,5).toString(),'%PDF-');
 const text=spawnSync('pdftotext',['-','-'],{input:printed,encoding:'utf8'});
 if(text.error?.code!=='ENOENT'){
  assert.equal(text.status,0);
  assert.match(text.stdout,/Test Musiker/);assert.match(text.stdout,/500,00/);
  assert.doesNotMatch(text.stdout,/Test Saal|Test Küche|Bargeld aufteilen/);
  console.log('PASS printed PDF contains only the artist receipt');
 }
 await page.evaluate(()=>window.paper.remove());
 await page.emulateMedia({media:'screen'});
 for(const expected of ['500,00','Test Musiker','Sommerfest Test','Teststadt','Unterschrift','Test Band'])assert.ok(print?.includes(expected),expected);
 await input(1,'proofConfirmed').check();
 await input(1,'legalName').fill('Test Musiker 2');
 assert.equal(await input(1,'proofConfirmed').isChecked(),false);
 await input(1,'proofConfirmed').check();
 const mode=root.locator('[name=restMode]');
 assert.equal(await mode.inputValue(),'club');
 await mode.selectOption('bank');
 assert.ok(await root.locator('[name=deposit]').isVisible());
 await mode.selectOption('event');
 assert.ok(await root.locator('[data-retain-help]').isVisible());
 assert.ok(await root.locator('[name=deposit]').isHidden());
 await root.locator('[data-use-rest]').click();
 await root.locator('[data-review]').click();
 assert.equal(await root.locator('[data-final]').isVisible(),true,await root.locator('[data-message]').innerText());
 assert.equal(await root.locator('[data-save]').isDisabled(),true);
 for(const width of [320,390,1100]){
  await page.setViewportSize({width,height:900});
  assert.ok(await root.evaluate(r=>r.scrollWidth<=r.clientWidth+1&&r.getBoundingClientRect().right<=innerWidth+1),'width '+width);
 }
 await root.locator('[data-confirm]').check();
 const waiting=page.waitForResponse(r=>r.request().method()==='POST'&&r.request().postData()?.includes('action=settle-cash'));
 await root.locator('[data-save]').click();
 const response=await waiting,body=await response.text();
 assert.equal(response.status(),200,body.slice(0,200));
 const result=JSON.parse(body);
 assert.equal(result.paid,90000);assert.equal(result.returned,0);assert.equal(result.retained,10000);assert.equal(result.details.length,3);
 assert.equal(await root.getByText('Original hochladen').count(),3);
 const pdf=root.getByText('PDF-Kopie ohne Unterschrift');await pdf.waitFor();
 const bytes=await page.request.get(new URL(await pdf.getAttribute('href'),base).href);
 assert.equal((await bytes.body()).subarray(0,5).toString(),'%PDF-');
 await page.goto(base+'&cash_settle=1&withdrawal='+id);
 assert.equal(await page.locator('[data-cash-settlement]').count(),0);
 assert.ok((await page.locator('body').innerText()).includes('nicht mehr frei'));
 assert.deepEqual(errors,[]);
 console.log('PASS actual bank row, three expenses, manual change, paper, review, posting, PDF, stale source and mobile layout');
}finally{await browser.close();}
