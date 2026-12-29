import {assignment} from './contact-assignment-browser.mjs';
import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(0,'utf8'));const{chromium}=await import(process.env.PLAYWRIGHT_MODULE);const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});let checks=0,posts=0;const check=(ok,label)=>{if(!ok)throw Error(label);checks++;};const url=q=>f.origin+'/vereinsverwaltung/?'+new URLSearchParams(q);const picker=p=>p.locator('[data-contact-choice]');
async function submit(p,button){const response=p.waitForResponse(r=>r.request().method()==='POST');await button.click();const r=await response;await p.waitForLoadState('load');return r;}
async function chooseLast(p){await picker(p).locator('[name=contact_query]').fill('100%_!');await submit(p,picker(p).getByRole('button',{name:'Suchen',exact:true}));await picker(p).waitFor();await picker(p).locator('input[type=radio]').check();}
try{for(const js of [true,false]){
 const c=await browser.newContext({viewport:{width:390,height:900},hasTouch:true,javaScriptEnabled:js});await c.route('**/*',r=>new URL(r.request().url()).origin===f.origin?r.continue():r.abort());const p=await c.newPage();c.on('request',r=>{if(r.method()==='POST')posts++;});await p.goto(f.origin+'/own-test-enter?role=admin');
 const start=js?'2026-10-15':'2028-10-15',end=js?'2027-10-15':'2029-10-15';
 const initial=await assignment(p,f,check,start,end);
 await initial.submit('preview');
 await p.locator('[data-assignment-accept] [name=assignment_approved]').check();
 await initial.submit('accept',[200,303]);
 await p.locator('[data-assignment-original]').waitFor();
 const duplicate=await assignment(p,f,check,start,end);
 await duplicate.submit('preview',409);
 check(await duplicate.held()&&await duplicate.selected()&&(await p.locator('body').innerText()).includes('bereits zugewiesen')&&await p.locator('[data-assignment-accept]').count()===0,'duplicate blocked with original contact, tariff and dates');
 for(const source of ['entry','goods']){await p.goto(url(source==='entry'?{view:'finance',tab:'receipts',entry:f.data.entry}:{view:'donations',tab:'goods',goods:f.data.goods}));await picker(p).waitFor();await chooseLast(p);const parent=picker(p).locator('xpath=ancestor::form');const heldVersion=await parent.locator('[name=source_version]').inputValue();const other=await c.newPage();const sourceUrl=p.url();await other.goto(sourceUrl);await picker(other).waitFor();await chooseLast(other);await submit(other,picker(other).locator('xpath=ancestor::form').getByRole('button',{name:'Kontakt zuordnen',exact:true}));await submit(p,parent.getByRole('button',{name:'Kontakt zuordnen',exact:true}));await picker(p).waitFor();check(await parent.locator('[name=source_version]').inputValue()===heldVersion&&await picker(p).locator('input[type=radio]').isChecked()&&(await p.locator('body').innerText()).includes('inzwischen geändert'),'rejected stale donor link preserves exact earlier source version and human choice');await other.close();await p.goto(sourceUrl);await picker(p).waitFor();await chooseLast(p);const r=await submit(p,picker(p).locator('xpath=ancestor::form').getByRole('button',{name:'Kontakt zuordnen',exact:true}));check(r.status()<400,'actual '+source+' source accepts consciously chosen final contact after explicit current review');}
 await c.close();
}console.log(JSON.stringify({save_browser_checks:checks,actual_posts:posts,external_actions:0}));}finally{await browser.close();}
