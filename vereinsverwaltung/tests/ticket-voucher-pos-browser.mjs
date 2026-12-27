import fs from 'node:fs/promises';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const f=JSON.parse(await fs.readFile(process.env.DVM_TICKET_POS_FIXTURE,'utf8'));
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,args:['--no-sandbox','--disable-dev-shm-usage']});
const folder=new URL('../../.local/browser-tests/tickets/',import.meta.url).pathname;
await fs.mkdir(folder,{recursive:true});let checks=0;
const check=(v,label)=>{assert.ok(v,label);checks++;};const errors=[];
const inspect=async(page)=>{
 await page.waitForLoadState('load');
 const layout=await page.evaluate(()=>({width:document.documentElement.clientWidth,scroll:document.documentElement.scrollWidth,url:location.href,font:getComputedStyle(document.documentElement).fontSize,wide:[...document.querySelectorAll('body *')].filter(e=>e.scrollWidth>e.clientWidth+3).slice(0,15).map(e=>[e.tagName,e.className,e.scrollWidth,e.clientWidth,e.textContent.slice(0,60)]),text:document.querySelector('b')?.parentElement?.textContent.slice(0,1700),out:[...document.querySelectorAll('body *')].filter(e=>e.getClientRects().length&&e.getBoundingClientRect().right>document.documentElement.clientWidth+2).slice(0,8).map(e=>[e.tagName,e.className,e.getBoundingClientRect().right]),small:[...document.querySelectorAll('input:not([type=hidden]),select,button')].filter(e=>e.getClientRects().length).filter(e=>parseFloat(getComputedStyle(e).fontSize)<16||e.getBoundingClientRect().height<44).map(e=>e.name||e.textContent)}));
 check(layout.scroll<=layout.width+2,'no horizontal scrolling '+JSON.stringify(layout));check(layout.small.length===0,'readable inputs and touch targets '+JSON.stringify(layout));
};
try{
 for(const js of [true,false])for(const width of [320,390,820])for(const zoom of [1,2]){
  const context=await browser.newContext({viewport:{width,height:900},javaScriptEnabled:js});const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));page.on('console',m=>{if(m.type()==='error')errors.push(m.text());});
  await page.goto(`${f.origin}/tickets/buy?event=${f.id}`);check(await page.locator('form.ticket-booking').count()===1,'one compact common booking form');
  if(zoom===2)await page.evaluate(()=>{document.documentElement.style.fontSize='200%';});
  await inspect(page);check(await page.getByLabel('Tickets',{exact:true}).count()===1&&await page.getByLabel('Gutschein',{exact:true}).count()===1,'ticket and voucher clearly distinct in common form');
  await page.goto(`${f.origin}/?shift=${f.shift}`);if(zoom===2)await page.evaluate(()=>{document.documentElement.style.fontSize='200%';});await inspect(page);
  await context.close();
 }
 const context=await browser.newContext({viewport:{width:390,height:844},isMobile:true,hasTouch:true});const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));page.on('console',m=>{if(m.type()==='error')errors.push(m.text());});
 await page.goto(`${f.origin}/tickets/buy?event=${f.id}`);await page.getByLabel('Gutschein',{exact:true}).selectOption(f.gift);await page.getByLabel('Name',{exact:true}).fill('Mobile Guest');await page.getByLabel('E-Mail',{exact:true}).fill('mobile@example.invalid');
 check((await page.locator('[data-ticket-total]').textContent()).includes('30,00'),'combined UI total reflects server catalogue');
 await page.getByRole('button',{name:'Weiter',exact:true}).tap();await page.waitForURL('**/tickets/order?access=*');const owned=page.url();
 check(await page.locator('.ticket-qr').count()===0,'no unpaid QR ticket or voucher');check((await page.locator('main').textContent()).includes('30,00'),'captured common original amount shown');
 await page.route('**/tickets/order?*',async route=>{
  if(route.request().method()!=='POST'){await route.continue();return;}
  const actual=await route.fetch({maxRedirects:0});const location=actual.headers().location;
  check(actual.status()===303&&/^https:\/\/checkout\.sumup\.com\/pay\/[a-f0-9-]+$/.test(location),'actual native payment POST returns validated original hosted redirect');
  // Keep this real HTTP contract inside the owned server; no external provider navigation.
  await route.fulfill({response:actual,headers:{...actual.headers(),location:f.origin+'/?synthetic-checkout=1'}});
 });
 await page.getByRole('button',{name:'Mit SumUp bezahlen',exact:true}).tap();await page.waitForURL('**/?synthetic-checkout=1');await page.goto(owned);
 check(await page.getByRole('heading',{name:/Eintrittsticket/}).count()===1,'canonical paid return directly shows admission');await inspect(page);
 check((await page.locator('main').textContent()).includes('Bestell-E-Mail wartet auf Versand'), 'actual paid customer page exposes queued confirmation and retained order link');
 const response=await context.request.get(f.origin+await page.locator('.ticket-qr').getAttribute('src'));const png=await response.body();await fs.writeFile(folder+'qr-ticket.png',png);
 const decode=async()=>{await page.addScriptTag({url:f.origin+'/assets/ticket-qr-decoder.js'});return page.evaluate(async()=>{const img=document.querySelector('.ticket-qr');if(!img.complete)await new Promise(r=>img.onload=r);const c=document.createElement('canvas');c.width=img.naturalWidth;c.height=img.naturalHeight;const ctx=c.getContext('2d');ctx.drawImage(img,0,0);const pixels=ctx.getImageData(0,0,c.width,c.height);return window.jsQR(pixels.data,c.width,c.height)?.data;});};
 const ticketCode=await decode();check(/^DVM:T:1:[a-f0-9]{32}:[a-f0-9]{32}$/.test(ticketCode),'independent pinned decoder reads actual admission PNG');
 await page.screenshot({path:folder+'mobile.png',fullPage:true});await page.getByRole('link',{name:'Nächstes',exact:true}).tap();
 check((await page.locator('main').textContent()).includes('Restguthaben')&&(await page.locator('main').textContent()).includes('20,00'),'next card is genuine value balance, not admission');
 const valueCode=await decode();check(/^DVM:V:1:[A-F0-9]{32}$/.test(valueCode),'independent decoder reads distinct value QR');
 const privateHtml=await page.content();check(!privateHtml.includes('synthetic-shared')&&!privateHtml.includes('hook_token'),'customer view exposes no provider credentials or hook');
 const invalid=await context.request.get(`${f.origin}/tickets/qr?access=${'0'.repeat(64)}&pass=${'0'.repeat(32)}`);check(invalid.status()===404,'foreign opaque order cannot download QR');
 await page.goto(`${f.origin}/?shift=${f.shift}`);await page.getByText('QR prüfen · Einlass / Gutschein',{exact:true}).tap();
 // Actual video frames from an owned canvas exercise camera decoding without accessing a device.
 await page.evaluate(async(base64)=>{
  const source=document.createElement('canvas');source.width=480;source.height=480;const ctx=source.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,480,480);const img=new Image();img.src='data:image/png;base64,'+base64;await img.decode();window.ticketCanvas=source;window.ticketImage=img;window.ticketTracks=[];window.ticketQrOn=false;window.ticketPaint=setInterval(()=>{ctx.fillStyle='white';ctx.fillRect(0,0,480,480);if(window.ticketQrOn)ctx.drawImage(img,50,50,380,380);},100);
  Object.defineProperty(navigator.mediaDevices,'getUserMedia',{configurable:true,value:async()=>{const stream=source.captureStream(10);window.ticketTracks.push(...stream.getTracks());return stream;}});
 },png.toString('base64'));
 await page.getByRole('button',{name:'QR scannen',exact:true}).tap();await page.waitForFunction(()=>document.querySelector('[data-ticket-video]').readyState>=2,{},{timeout:5000}).catch(async e=>{throw new Error(JSON.stringify(await page.evaluate(()=>({status:document.querySelector('[data-ticket-camera-status]').textContent,tracks:window.ticketTracks.map(t=>t.readyState),video:document.querySelector('[data-ticket-video]').readyState})))+' '+errors.join(';')+' '+e.message)});await page.getByRole('button',{name:'Kamera schließen',exact:true}).tap();
 check(await page.evaluate(()=>window.ticketTracks.every(t=>t.readyState==='ended')),'closing scanner stops owned camera tracks');
 await page.getByRole('button',{name:'QR scannen',exact:true}).tap();await page.waitForFunction(()=>document.querySelector('[data-ticket-video]').readyState>=2,{},{timeout:5000}).catch(async e=>{throw new Error(JSON.stringify(await page.evaluate(()=>({status:document.querySelector('[data-ticket-camera-status]').textContent,tracks:window.ticketTracks.map(t=>t.readyState),video:document.querySelector('[data-ticket-video]').readyState})))+' '+errors.join(';')+' '+e.message)});await page.evaluate(()=>{window.ticketQrOn=true;});
 await page.getByRole('button',{name:'Einlass bestätigen',exact:true}).waitFor();check(await page.getByText('Eintrittsticket',{exact:true}).count()===1,'actual camera posts preview with explicit type');
 check((await context.request.get(owned)).status()===200,'customer remains readable after staff preview');await page.getByRole('button',{name:'Einlass bestätigen',exact:true}).tap();await page.getByText(/Einlass jetzt bestätigt/).waitFor();check(await page.getByRole('button',{name:'Einlass bestätigen',exact:true}).count()===0,'once redeemed admission cannot be offered for second check-in');
 await page.getByLabel('QR-Code oder Gutscheincode',{exact:true}).fill(valueCode);await page.getByRole('button',{name:'Prüfen',exact:true}).tap();await page.getByText('Wertgutschein',{exact:true}).waitFor();check((await page.locator('.ticket-scan').textContent()).includes('20,00'),'same scanner displays voucher remaining value');
 await page.waitForLoadState('domcontentloaded');await page.locator(`[data-product="${f.drink}"]`).tap();check(!(await page.locator('#pos-save-cart').isDisabled()),'cart enables after actual touch '+JSON.stringify({errors,debug:await page.evaluate(()=>({cart:typeof cart,lines:document.querySelector('#pos-lines')?.value,scripts:[...document.scripts].map(s=>s.src)}))}));await page.getByRole('button',{name:'Warenkorb übernehmen',exact:true}).tap();
 await page.locator('[data-pos-mixed]>summary').tap();check(await page.locator('[data-pos-mixed]').getByLabel('Wertgutschein-Code',{exact:true}).inputValue()===valueCode.slice(8),'scanned original voucher is transferred to payment form');await page.getByRole('button',{name:'Zahlungsaufteilung übernehmen',exact:true}).tap();await page.getByRole('link',{name:'Originalbeleg anzeigen & drucken',exact:true}).waitFor();await inspect(page);
 await page.goto(owned+'&ticket=2');check((await page.locator('main').textContent()).includes('17,00'),'actual cashier partial payment immediately appears as owner remaining balance');
 await page.screenshot({path:folder+'voucher-mobile.png',fullPage:true});
 await page.goto(`${f.origin}/?shift=${f.shift}`);await page.locator(`[data-product="${f.drink}"]`).tap();await page.getByRole('button',{name:'Warenkorb übernehmen',exact:true}).tap();check(await page.locator('[data-pos-mixed] input[name=voucher_code]').inputValue()===''&&await page.locator('[data-pos-mixed] input[name=voucher_amount]').inputValue()==='0.00','a new buyer never inherits the previous value voucher');const cashForm=page.locator('form:has([name=tender_mode][value=cash])');check(await cashForm.getByLabel('Bargeld erhalten',{exact:true}).inputValue()==='3.00','cash mode starts with the real full total already entered');await cashForm.getByLabel('Bargeld erhalten',{exact:true}).fill('5,00');await page.waitForFunction(()=>document.querySelector('[data-pos-change]')?.textContent.includes('2,00'),{},{timeout:10000}).catch(async e=>{throw Error('Cash change '+JSON.stringify(await cashForm.evaluate(n=>({text:n.querySelector('[data-pos-change]').textContent,received:n.querySelector('[data-pos-received]').value,total:n.querySelector('[data-pos-received]').dataset.posTotal})))+' '+errors.join(';')+' '+e.message);});check((await cashForm.locator('[data-pos-change]').innerText()).includes('2,00'),'actual cash change updates immediately before payment');await cashForm.getByRole('button',{name:'Barzahlung abschließen',exact:true}).tap();await page.getByRole('link',{name:'Originalbeleg anzeigen & drucken',exact:true}).waitFor();await inspect(page);await context.close();
 const managerContext=await browser.newContext({viewport:{width:820,height:1000},javaScriptEnabled:true});const manager=await managerContext.newPage();manager.on('pageerror',e=>errors.push(e.message));await manager.goto(`${f.origin}/owned-registers?shift=${f.shift}`);
 const openRegister=async(name,reader)=>{const form=manager.locator('form:has([name=operation][value=open])');await form.getByLabel('Name dieser Kasse',{exact:true}).fill(name);await form.getByLabel('Kartenleser dieser Kasse',{exact:true}).selectOption(reader);await form.getByLabel('Veranstaltung',{exact:true}).selectOption(f.benefit);await form.getByLabel('Zielkonto für diese Handkasse',{exact:true}).selectOption(f.cash);await form.getByRole('button',{name:'Schicht öffnen',exact:true}).click();await manager.locator('[data-pos-shift-balance] h2').filter({hasText:name}).waitFor();return new URL(manager.url()).searchParams.get('shift');};
 const left=await openRegister('Einlass links','READER_OWN_1'),right=await openRegister('Theke rechts','READER_OWN_2');check(left!==right&&await manager.locator('.pos-shifts a').filter({hasText:'Einlass links'}).count()===1&&await manager.locator('.pos-shifts a').filter({hasText:'Theke rechts'}).count()===1,'actual manager opens and selects two named registers for the same event and cash ledger');
 for(const[shift,quantity,counted]of[[left,1,'3,00'],[right,2,'6,00']]){await manager.goto(`${f.origin}/owned-registers?shift=${shift}`);for(let n=0;n<quantity;n++)await manager.locator(`[data-product="${f.drink}"]`).click();await manager.getByRole('button',{name:'Warenkorb übernehmen',exact:true}).click();await manager.locator('form:has([name=tender_mode][value=cash])').getByRole('button',{name:'Barzahlung abschließen',exact:true}).click();await manager.getByRole('link',{name:'Originalbeleg anzeigen & drucken',exact:true}).waitFor();const closing=manager.locator('details.pos-panel').filter({has:manager.getByText('Verkäufe & Schichtabschluss',{exact:true})});await closing.locator(':scope>summary').click();await closing.getByLabel('Bargeld einschließlich Anfangsbestand',{exact:true}).fill(counted);await closing.getByRole('button',{name:'Abschließen & einmalig in Handkasse übernehmen',exact:true}).click();await manager.getByText('Beim Abschluss gezählt:',{exact:false}).waitFor();await inspect(manager);check((await manager.locator('[data-pos-shift-balance]').innerText()).includes('Abgeschlossen'),'actual manager closes only the selected register and sees its own counted cash');}
 await manager.locator('[data-pos-event-summary]>summary').click();check((await manager.locator('[data-pos-event-summary]').innerText()).includes('15,00'),'actual event overview combines original voucher and cash sales from all registers without opening floats');
 await manager.setViewportSize({width:360,height:800});
 await manager.goto(f.origin+'/owned-registers?desk=practice');
 await manager.locator('[data-product="a"]').click();await manager.locator('[data-product="b"]').click();
 await manager.locator('[data-demo-given]').fill('20,00');await manager.locator('#pos-save-cart').click();
 check((await manager.locator('[data-demo-out]').innerText()).includes('5,50')&&await manager.locator('form').count()===0,'phone practice gives change without posting');
 await manager.goto(f.origin+'/owned-registers?desk=settings');
 check(await manager.locator('[name=mode]').count()===3&&!(await manager.locator('[name=clearing]').isVisible()),'open cash does not require the SumUp settings');
 await manager.locator('[name=cash_account]').selectOption({index:1});
 await manager.getByText('Kassenweg speichern',{exact:true}).click();
 await manager.waitForURL(/notice=saved/);
 await manager.locator('[name=reference]').fill('Synthetic report');
 await manager.locator('[name=counted]').fill('15,50');
 await manager.locator('[name=paper_total]').fill('15,50');
 check((await manager.locator('[data-count-summary]').innerText()).includes('15,50')&&await manager.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'paper count at phone width without overflow');
 await manager.locator('[name=confirm]').check();
 await manager.getByText('Tagesbericht verbindlich buchen',{exact:true}).click();
 await manager.waitForURL(/notice=posted/);
 check((await manager.locator('main').innerText()).includes('Gebucht · 15,50'),'cash-only report posts with no SumUp credentials or payment');
 await manager.goto(f.origin+'/owned-registers?desk=settings');
 await manager.locator('[name=mode][value=sumup]').check();
 await manager.locator('[name=cash_account]').selectOption(f.zCash);
 await manager.locator('[name=clearing]').selectOption(f.zClearing);
 await manager.locator('[name=since_day]').fill(f.zDay);
 await manager.getByText('Kassenweg speichern',{exact:true}).click();
 await manager.waitForURL(/notice=saved/);
 await manager.goto(f.origin+'/owned-registers?desk=day');
 check(await manager.locator('[name=day]').first().inputValue()===f.zDay,'oldest unconfirmed date opens automatically');
 const csv='Z_KASSE_ID;Z_NR;Z_BUCHUNGSTAG;Z_SE_BARZAHLUNGEN;Z_SE_ZAHLUNGEN\nDemo;3;'+f.zDay+';11,90;11,90\n';
 await manager.locator('[name=original]').setInputFiles({name:'z.csv',mimeType:'text/csv',buffer:Buffer.from(csv)});
 await manager.getByText('Datei archivieren',{exact:true}).click();
 await manager.waitForURL(/notice=archived/);
 const proposal=manager.locator('.desk-review');
 check((await proposal.innerText()).includes('21,90')&&await proposal.locator('button').count()===1,'one button for original, allocated sale, expected cash');
 check(await manager.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'SumUp day fits phone screen');
 await proposal.locator('button').click();
 await manager.waitForURL(/notice=posted/);
 check((await manager.locator('main').innerText()).includes('Gebucht · 11,90')&&await proposal.count()===0,'one click posts reviewed original and dismisses proposal');
 const payout='Auszahlungsdatum;Auszahlungsreferenz;Auszahlungsbetrag;Gebühren;Währung\n'+f.zDay+';SUMTEST;5,62;0,08;EUR\n';
 await manager.locator('[name=report_type]').selectOption('payout');
 await manager.locator('[name=original]').setInputFiles({name:'payout.csv',mimeType:'text/csv',buffer:Buffer.from(payout)});
 await manager.getByText('Datei archivieren',{exact:true}).click();
 await manager.waitForURL(/notice=archived/);
 const reports=await manager.locator('main').innerText();
 check(reports.includes('Auszahlung 5,62')&&reports.includes('SumUp-Abgleich offen')&&reports.includes('Gebucht · 11,90')&&await proposal.count()===0,'payout attachment without mail stays unconfirmed and does not reopen the posted day');
 check(await manager.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'uploaded payout fits phone screen');
 await managerContext.close();
 const noJs=await browser.newContext({viewport:{width:320,height:844},javaScriptEnabled:false});const plain=await noJs.newPage();await plain.goto(`${f.origin}/tickets/buy?event=${f.id}`);await plain.getByLabel('Tickets',{exact:true}).selectOption('0');await plain.getByLabel('Gutschein',{exact:true}).selectOption(f.gift);await plain.getByLabel('Name',{exact:true}).fill('No JS Guest');await plain.getByLabel('E-Mail',{exact:true}).fill('nojs@example.invalid');await plain.getByRole('button',{name:'Weiter',exact:true}).click();await plain.waitForURL('**/tickets/order?access=*');check((await plain.locator('main').textContent()).includes('20,00')&&await plain.locator('.ticket-qr').count()===0,'real no-JS voucher-only form submits original order without premature QR');await inspect(plain);await noJs.close();
 check(errors.length===0,'no browser JavaScript errors '+JSON.stringify(errors.map(e=>e.replace(/[a-f0-9]{32,}/gi,'[redacted]'))));console.log(JSON.stringify({checks,status:'passed',actual_camera_frames:true,live_transport:false}));
}finally{await browser.close();}
