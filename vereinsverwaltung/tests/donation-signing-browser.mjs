import fs from 'node:fs';
import {execFileSync} from 'node:child_process';
import assert from 'node:assert/strict';
const fixture=JSON.parse(fs.readFileSync(0,'utf8'));
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});
const origin=fixture.origins.front;
try{
 const page=await browser.newPage({viewport:{width:390,height:900},hasTouch:true,serviceWorkers:'block'});
 await page.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():r.abort());
 page.on('pageerror',e=>console.error(e.message));
 page.setDefaultTimeout(16000);
 await page.goto(origin+'/login');
 await page.locator('[name=email]').fill(fixture.accounts.admin.email);
 await page.locator('[name=password]').fill(fixture.password);
 await Promise.all([page.waitForURL(u=>u.pathname==='/vereinsverwaltung/'),page.getByRole('button',{name:/Anmelden und Vereinsmanager öffnen|Sign in and open club manager/}).click()]);
 const doc=fixture.data.doc;
 await page.goto(origin+'/vereinsverwaltung/?view=documents&doc='+doc);
 const upload=page.locator('[data-signed-upload]');
 await upload.waitFor();
 for(const width of [320,390]){
  await page.setViewportSize({width,height:900});
  assert.ok(await upload.evaluate(node=>node.scrollWidth<=node.clientWidth+1&&node.getBoundingClientRect().right<=innerWidth),'mobile upload fits '+width);
 }
 console.log('PASS mobile upload at 320 and 390');
 const panel=page.locator('[data-personal-approval]');
 await panel.locator('summary').click();
 assert.equal(await panel.locator('canvas,[name=drawing],[name=signature]').count(),0);
 await panel.locator('[name=checked]').check();
 await panel.locator('[data-approve]').click();
 await page.getByText('Interne Prüfung ansehen').waitFor();
 assert.ok(await upload.isVisible());
 console.log('PASS online review leaves upload open');
 const archive=page.locator('[data-paper-archive]');
 await archive.locator('summary').click();
 await archive.locator('[name=location]').fill('Spendenordner 2026, Fach 1');
 await archive.locator('[name=paper_checked]').check();
 await archive.locator('button').click();
 await page.getByRole('heading',{name:'Doppel auf Papier abgelegt'}).waitFor();
 assert.equal(await page.getByText('Unterschriebenes PDF herunterladen').count(),0);
 assert.equal(await archive.count(),0);
 await page.getByText('Optional einen Scan hinzufügen').click();
 const template=await (await page.request.get(origin+'/vereinsverwaltung/?document_file='+doc)).body();
 const scan=execFileSync(process.env.VEREIN_PYTHON||'python3',['-c',`
import io,sys
from reportlab.pdfgen.canvas import Canvas
from pypdf import PdfReader,PdfWriter
page=PdfReader(io.BytesIO(sys.stdin.buffer.read())).pages[0]
overlay=io.BytesIO()
c=Canvas(overlay)
c.drawString(390,168,'Testunterschrift')
c.save()
page.merge_page(PdfReader(overlay).pages[0])
out=PdfWriter()
out.add_page(page)
buf=io.BytesIO()
out.write(buf)
sys.stdout.buffer.write(buf.getvalue())
`],{input:template});
 await upload.locator('input[type=file]').setInputFiles({name:'unterschrieben.pdf',mimeType:'application/pdf',buffer:scan});
 await upload.locator('[name=checked]').check();
 await upload.locator('button').click();
 await page.getByRole('heading',{name:'Unterschriebene Fassung hinterlegt'}).waitFor();
 assert.equal(await upload.count(),0);
 assert.ok(await page.getByText('Unterschriebenes PDF herunterladen').isVisible());
 console.log('PASS signed scan accepted');
 const settings=origin+'/vereinsverwaltung/?view=settings&section=tax';
 await page.goto(settings);
 const section=page.locator('#settings-tax-receipts');
 for(const width of [1120,390,320]){
  await page.setViewportSize({width,height:900});
  const group=section.locator('.receipt-notification');
  const box=await group.evaluate(node=>[...node.querySelectorAll('label')].map(e=>e.getBoundingClientRect().toJSON()));
  assert.equal(box.length,2);
  assert.ok(width>760?box[0].right<=box[1].left&&box[0].top<box[1].bottom:box[0].bottom<=box[1].top,'adjacent dated checkbox at '+width);
  assert.ok(await group.evaluate(node=>node.scrollWidth<=node.clientWidth+1&&node.getBoundingClientRect().right<=innerWidth),'notification fits at '+width);
 }
 await page.setViewportSize({width:390,height:900});
 await section.locator('a[href*="vorstands-unterschrift"]').click();
 const board=page.locator('[data-board-signature]');
 await board.waitFor();
 const png=await page.evaluate(()=>{
  const canvas=document.createElement('canvas');canvas.width=400;canvas.height=96;
  const pen=canvas.getContext('2d');pen.fillStyle='white';pen.fillRect(0,0,400,96);
  pen.lineWidth=3;pen.beginPath();
  for(let i=8;i<390;i++)pen.lineTo(i,45+30*Math.sin(i/17));
  pen.stroke();return canvas.toDataURL().split(',')[1];
 });
 await board.locator('[name=signature]').setInputFiles({name:'test.png',mimeType:'image/png',buffer:Buffer.from(png,'base64')});
 await board.locator('[data-signature-preview]').waitFor();
 if(await board.locator('.live-upload').count())await board.locator('.upload-ready').waitFor();
 await board.locator('[name=reviewed]').check();
 await board.locator('button[type=submit]').click();
 await page.locator('#vorstands-unterschrift > img').waitFor();
 console.log('PASS board image uploaded through tax settings link');
 await page.goto(settings);
 await section.locator('[name="data[receipt_notified_on]"]').fill('2025-02-04');
 await section.locator('[name="data[electronic_receipts]"]').check();
 await page.locator('form[data-settings-form] .settings-actions button').click();
 await section.getByText('Faksimile eingeschaltet').waitFor();
 assert.match(await section.innerText(),/04\.02\.2025/);
 assert.doesNotMatch(await section.innerText(),/Ausstellung gesperrt/);
} catch(error){
 for(const ctx of browser.contexts())for(const p of ctx.pages())console.error((await p.locator('main').innerText({timeout:1500}).catch(()=>'' )).slice(0,1300));
 throw error;
} finally{await browser.close();}
