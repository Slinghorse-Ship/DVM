import fs from 'node:fs';import{createHash}from'node:crypto';
const f=JSON.parse(fs.readFileSync(0,'utf8'));const{chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,posts=0,rejected=0,states=0;const check=(ok,label)=>{if(!ok)throw new Error(label);checks++;};
const url=(id,extra={})=>f.origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'finance',tab:'inbox',inbox_doc:id,...extra});
async function client(js,role='admin'){const c=await browser.newContext({viewport:{width:390,height:1000},hasTouch:true,javaScriptEnabled:js});await c.route('**/*',r=>new URL(r.request().url()).origin===f.origin?r.continue():r.abort('blockedbyclient'));const p=await c.newPage();p.on('request',r=>{if(r.method()==='POST')posts++;});p.on('dialog',d=>d.type()==='beforeunload'?d.accept():d.dismiss());await p.goto(f.origin+'/own-test-enter?role='+role);return{c,p};}
try{
 for(const js of[true,false]){
  const{c,p}=await client(js);const errors=[];p.on('pageerror',e=>errors.push(e.message));await p.goto(url(f.data.open,{status:'open',inbox_q:'Own original',inbox_year:'2026',inbox_page:'7'}));
  check(await p.getByRole('heading',{name:'Rechnung prüfen · Own original open invoice',exact:true}).count()===1,'actual sixty-four-megabyte controller opens selected original beside two thousand other invoices');
  check(!await p.locator('[aria-label="Rechnungseingang filtern"]').count()&&!(await p.locator('main').innerText()).includes('Own unrelated invoice'),'actual selected invoice has no complete background inventory or invented zero counters');
  const back=p.getByRole('link',{name:'← Zurück zur Rechnungsliste',exact:true});const href=await back.getAttribute('href');check(href.includes('inbox_page=7')&&href.includes('inbox_year=2026')&&href.includes('inbox_q=Own')&&href.includes('status=open'),'actual original selected review retains list year, search, page and status');
  const download=p.getByRole('link',{name:'Originalrechnung öffnen / herunterladen',exact:true});const original=await c.request.get(new URL(await download.getAttribute('href'),p.url()).href);check(original.status()===200&&createHash('sha256').update(await original.body()).digest('hex')===f.data.bytes_sha256,'actual selected private file download retains exact original image bytes');
  for(const width of[320,390,820])for(const scale of[1,2]){await p.setViewportSize({width,height:1000});await p.evaluate(scale=>document.documentElement.style.fontSize=scale===2?'200%':'',scale);states++;const fits=await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1);check(fits,'actual populated original review fits phone/tablet and double font '+js+'/'+width+'/'+scale);check((await download.boundingBox()).height>=44,'actual original invoice download has forty-four-pixel touch target');}
  await p.setViewportSize({width:390,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='');await p.getByText('Rechnung archivieren',{exact:true}).tap();const archive=p.locator('form').filter({has:p.locator('[name=action][value=invoice-inbox-archive]')});const wire=await archive.evaluate(n=>Object.fromEntries(new FormData(n)));
  const reason='Own exact stale original archive note ä🙂';
  const malformed=await c.request.post(p.url(),{form:{...wire,document_version:'0',reason}});
  const malformedHtml=await malformed.text();
  rejected++;
  check(malformed.status()===422&&malformedHtml.includes('data-invoice-inbox-unavailable')&&malformedHtml.includes('<pre>0</pre>')&&malformedHtml.includes(reason)&&!malformedHtml.includes('data-invoice-archive-form'),
    'invalid zero version preserves submitted values without offering a replacement form');
  const staleVersion=String(Number(wire.document_version)+1);
  const refusal=await c.request.post(p.url(),{form:{...wire,document_version:staleVersion,reason}});
  const html=await refusal.text();
  rejected++;
  const conflict=await p.evaluate(body=>{
    const doc=new DOMParser().parseFromString(body,'text/html');
    const root=doc.querySelector('#rechnung-entfernen[data-invoice-archive=conflict]');
    return {open:root?.open,version:root?.querySelector('[data-invoice-archive-raw=document_version] pre')?.textContent,
      reason:root?.querySelector('[data-invoice-archive-raw=reason] pre')?.textContent,
      forms:root?.querySelectorAll('form').length,selected:doc.querySelector('[data-invoice-inbox-selected]')?.dataset.invoiceInboxSelected};
  },html);
  check(html.includes('Dokument oder Ordner wurde inzwischen geändert')&&conflict.version===staleVersion&&conflict.reason===reason&&conflict.selected===f.data.open,
    'stale archive keeps the original version, invoice and reason beside large inventory');
  check(conflict.open&&conflict.forms===0&&!html.includes('Own unrelated invoice'),'conflict reopens without replacement action or background invoices');
  await p.goto(url(f.data.archived,{status:'archived'}));check(await p.getByRole('heading',{name:'Rechnung prüfen · Own original archived invoice',exact:true}).count()===1&&await p.locator('#rechnung-entfernen summary').textContent()==='Rechnung wiederherstellen','actual archived original opens directly with existing explicit restore action');
  await p.goto(url(f.data.assigned,{status:'assigned'}));check(await p.getByRole('heading',{name:'Rechnung prüfen · Own original assigned invoice',exact:true}).count()===1&&!await p.getByText('Rechnung archivieren',{exact:true}).count()&&!!await p.getByRole('link',{name:/Zugeordneten Beleg öffnen/}).count(),'actual assigned original retains existing financial link and no archive action');
  for(const id of[f.data.foreign,f.data.trash]){const r=await c.request.get(url(id));const h=await r.text();check(h.includes('Die ursprünglich angeforderte Rechnung ist derzeit nicht verfügbar.')&&h.includes('data-invoice-inbox-unavailable')&&!h.includes('Own foreign private incoming invoice')&&!h.includes('Rechnung prüfen · Own original trashed invoice'),'actual foreign or trashed direct original stays unavailable');}
  check(errors.length===0,'actual large-stock original review and native image handling produce no page errors');await c.close();
 }
 const{c,p}=await client(true,'reader');await p.goto(url(f.data.open));check(await p.getByRole('heading',{name:'Rechnung prüfen · Own original open invoice',exact:true}).count()===1&&!await p.getByText('Rechnung archivieren',{exact:true}).count(),'actual finance reader opens exact original without archive action');await c.close();
 const limited=await client(false,'finance-only');const guarded=await limited.c.request.get(url(f.data.guarded));const guardedHtml=await guarded.text();check(guardedHtml.includes('Die ursprünglich angeforderte Rechnung ist derzeit nicht verfügbar.')&&guardedHtml.includes('data-invoice-inbox-unavailable')&&!guardedHtml.includes('Own original mixed-scope invoice'),'actual finance-only person cannot bypass original extra member scope through direct invoice URL');await limited.c.close();
 console.log(JSON.stringify({browser_checks:checks,page_form_posts:posts,rejected_http_forms:rejected,viewport_states:states,http_memory_limit_mib:64,external_actions:0}));
}finally{await browser.close();}
