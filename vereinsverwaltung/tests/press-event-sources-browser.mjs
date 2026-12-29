import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(0,'utf8'));
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,posts=0;const check=(ok,label)=>{if(!ok)throw new Error(label);checks++;};
const url=(mode,extra={})=>{const q={view:'press',section:'events',...extra};if(mode==='integrated'&&q.item){q.native_item=q.item;delete q.item;}return f.origin+(mode==='integrated'?'/vereinsverwaltung/':'/')+'?'+new URLSearchParams(q);};
async function loaded(p){await p.locator('.event-draft-workspace').waitFor();await p.waitForLoadState('load');}
async function fit(p,label){await p.waitForLoadState('load');let ok=false;for(let i=0;i<20;i++){if(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)){ok=true;break;}await p.waitForTimeout(50);}if(!ok){await p.screenshot({path:'/tmp/press-event-sources-overflow.png',fullPage:true});throw new Error('Actual event viewport overflow '+label);}check(ok,'actual press event source fits '+label);}
async function client(mode,js,role='admin'){
 const c=await browser.newContext({viewport:{width:390,height:900},hasTouch:true,javaScriptEnabled:js});await c.route('**/*',r=>new URL(r.request().url()).origin===f.origin?r.continue():r.abort('blockedbyclient'));const p=await c.newPage();p.on('request',r=>{if(r.method()==='POST')posts++;});await p.goto(f.origin+'/own-test-enter?mode='+mode+'&module=press&role='+role);await loaded(p);return{c,p};
}
async function original(p,mode,expected){await p.locator('.press-event-origin').waitFor();await p.locator('.press-event-origin summary').click();check((await p.locator('.press-event-origin').innerText()).includes(expected),'actual composer identifies its exact independent event origin');check((await p.locator('.compose-paper [name=title]').inputValue()).includes(expected),'actual press draft keeps selected title');await fit(p,'prepared '+mode);}
async function prepare(p,card,mode,title){
 const key=await card.locator('[name=event_request_key]').inputValue();
 await card.getByRole('button',{name:'Presseentwurf vorbereiten',exact:true}).click();
 const receipt=p.locator('[data-event-original="'+key+'"]');
 await receipt.waitFor();
 check(await receipt.locator('h3').innerText()===title,'saved receipt identifies the exact event');
 const [draft]=await Promise.all([p.waitForEvent('popup'),receipt.getByRole('link',{name:'Entwurf öffnen',exact:true}).click()]);
 await draft.waitForLoadState('load');
 const destination=new URL(draft.url());
 check(destination.origin===f.origin&&destination.searchParams.get('section')==='compose'&&
  !!destination.searchParams.get(mode==='integrated'?'native_item':'item'),'receipt opens the saved press draft');
 await original(draft,mode,title);
 return draft;
}
try{
 for(const mode of['native','integrated'])for(const js of[true,false]){
  const{c,p}=await client(mode,js);const errors=[];c.on('weberror',e=>errors.push(e.error().message));console.log('Checking actual press event workflow '+mode+'/'+js);
  await p.locator('.social-filters [name=q]').fill('Browser original event');await p.locator('.social-filters button').click();await p.waitForURL(u=>u.searchParams.get('q')==='Browser original event');await loaded(p);check(await p.locator('.event-draft-workspace [data-event-source]').count()===6&&(await p.locator('[role=status]').allTextContents()).join(' ').includes('19 Veranstaltungen'),'actual title filter counts nineteen originals with only six cards');
  await p.locator('.website-pagination').getByRole('link',{name:'Weiter',exact:true}).click();await p.waitForURL(u=>u.searchParams.get('seite')==='2');await loaded(p);check(new URL(p.url()).searchParams.get('q')==='Browser original event'&&new URL(p.url()).searchParams.get('source')==='website','actual JS and plain pagination preserve source and filter');await p.reload();await loaded(p);check(await p.locator('.event-draft-workspace [data-event-source]').count()===6&&(await p.locator('[role=status]').allTextContents()).join(' ').includes('Seite 2 von 4'),'real reload resumes the selected event page');
  const first=p.locator('[data-event-source]').first();
  const selected=await first.locator('h3').innerText(),id=await first.getAttribute('data-event-source');
  const revision=first.locator('[name="event[revision]"]');
  check(await revision.inputValue()!=='1','stale revision differs from published version');
  const originalUrl=p.url(),key=await first.locator('[name=event_request_key]').inputValue();
  await revision.evaluate(el=>el.value='1');
  const [stale]=await Promise.all([p.waitForResponse(r=>r.request().method()==='POST'),first.getByRole('button',{name:'Presseentwurf vorbereiten',exact:true}).click()]);
  const correction=p.locator('.event-selection-correction');
  await correction.waitFor();
  check(stale.status()===422&&(await correction.getByRole('alert').innerText()).includes('inzwischen geändert')&&
   await correction.locator('[name=event_request_key]').inputValue()===key&&
   await correction.locator('[name="event[event_id]"]').inputValue()===id&&
   await correction.locator('[name="event[revision]"]').inputValue()==='1'&&
   await p.locator('[data-event-original]').count()===0,'stale source rejected and original choice retained');
  p.once('dialog',dialog=>dialog.accept());
  await p.goBack({waitUntil:'load'});
  await p.reload();await loaded(p);
  check(p.url()===originalUrl&&await p.locator('[data-event-source]').count()===6&&
   await first.getAttribute('data-event-source')===id&&await revision.inputValue()!=='1','back restores all six current choices with original filter, page and source');
  const prepared=await prepare(p,first,mode,selected);
  check((await prepared.locator('.compose-paper [name=body_html]').first().inputValue()).includes('Original own hall Example road 2'),'real prepared body contains full source location');await prepared.close();
  if(mode==='integrated'){
   await p.goto(url(mode,{source:'manager',q:'Browser calendar original'}));await loaded(p);check(await p.locator('.event-draft-workspace [data-event-source]').count()===6,'actual calendar source also shows six originals');const card=p.locator('.event-draft-workspace [data-event-source]').first();const before=posts;await card.getByRole('button',{name:'Presseentwurf vorbereiten',exact:true}).click();await p.waitForTimeout(150);check(posts===before&&await card.locator('input[type=checkbox][name="event[internal_confirm]"]').evaluate(el=>!el.validity.valid),'native browser validation blocks an unconfirmed internal calendar copy');const title=await card.locator('h3').innerText();await card.locator('input[type=checkbox][name="event[internal_confirm]"]').check();const calendar=await prepare(p,card,mode,title);check((await calendar.locator('.compose-paper [name=body_html]').first().inputValue()).includes('Own original calendar detail')&&!(await calendar.locator('main').innerText()).includes('Private original attendee'),'actual confirmed calendar draft contains human details without participants');await calendar.close();
  }
  await p.goto(url(mode,{section:'compose',item:f.events[mode].original}));await original(p,mode,'Browser original event 000');check(errors.length===0,'real press event operations have no script error');await c.close();
  const matrix=await client(mode,js);for(const source of(mode==='integrated'?['website','manager']:['website']))for(const width of[320,390,820])for(const zoom of[1,2]){
   await matrix.p.setViewportSize({width,height:900});await matrix.p.goto(url(mode,{source,q:source==='manager'?'Browser calendar original':'Browser original event'}));await loaded(matrix.p);if(zoom===2)await matrix.p.evaluate(()=>document.documentElement.style.fontSize='200%');check(await matrix.p.locator('.event-draft-workspace [data-event-source]').count()===6,'all actual phone tablet and font states stay bounded to six source cards');await fit(matrix.p,mode+'/'+source+'/'+js+'/'+width+'/'+zoom);if(source==='manager'){
    const boxes=await matrix.p.locator('input[type=checkbox][name="event[internal_confirm]"]').evaluateAll(nodes=>nodes.map(node=>{
      const rect=node.getBoundingClientRect();
      return [rect.width,rect.height,node.closest('label').getBoundingClientRect().height];
    }));
    console.log(JSON.stringify({mode,js,width,zoom,boxes}));
    check(boxes.length===6&&boxes.every(([w,h,label])=>w>=24&&h>=24&&label>=44),'every internal confirmation remains touch sized');
  }check((await matrix.p.locator('.event-draft-workspace [data-event-source] button').first().boundingBox()).height>=44,'actual prepare control has touch height');await matrix.p.locator('.social-filters [name=q]').focus();await matrix.p.keyboard.press('Tab');check(await matrix.p.locator('.social-filters [name=archiv]').evaluate(el=>el===document.activeElement),'keyboard reaches the event period without scrolling through years of sources');
  }await matrix.c.close();
 }
 for(const mode of['native','integrated']){const{c,p}=await client(mode,false,'reader');check(await p.locator('.event-draft-workspace [data-event-source]').count()===6&&!await p.getByRole('button',{name:'Presseentwurf vorbereiten',exact:true}).count(),'actual read-only source user sees originals without creation controls');await p.goto(url(mode,{section:'compose',item:f.events[mode].original}));await p.locator('.edition-reading').waitFor();check(!await p.locator('.compose-paper [name=title]').count(),'actual reader cannot edit a source-created draft');await fit(p,'reader '+mode);await c.close();}
 console.log(JSON.stringify({browser_checks:checks,actual_posts:posts,external_actions:0}));
}finally{await browser.close();}
