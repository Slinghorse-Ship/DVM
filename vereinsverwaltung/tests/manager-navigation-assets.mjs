// Browser component test. All requests are intercepted, including the first HTML.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const origin='http://127.0.0.1:39101',path='/vereinsverwaltung/';
const scripts=['manager-lifecycle.js','manager-navigation.js'];
const files=[...scripts,...Array.from('abcdefg',id=>id+'.css')];
const config={
  views:['finance','calendar','gema'],protocol:'test',identity:'test',
  assets:Object.fromEntries(files.map(name=>[name,{kind:name.endsWith('css')?'style':'script',url:name}]))
};
function html(order){
  assert.match(order,/^[a-g]*$/);
  const links=Array.from(order,id=>`<link rel="stylesheet" href="${id}.css">`).join('');
  const modules=scripts.map(name=>`<script defer src="${name}"></script>`).join('');
  return `<!doctype html><html lang="de"><head><title>${order}</title>
   <meta name="manager-navigation" content='${JSON.stringify(config)}'>${links}${modules}
   </head><body><aside id="navigation"></aside><header class="topbar"></header>
   <main id="main" tabindex="-1">${order}</main></body></html>`;
}

const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});
const counts={},errors=[];
let release,seen;
const paused=new Promise(resolve=>{release=resolve;});
const pending=new Promise(resolve=>{seen=resolve;});
try{
  const page=await browser.newPage({serviceWorkers:'block'});
  page.setDefaultTimeout(5000);
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',async route=>{
    const url=new URL(route.request().url()),name=url.pathname.split('/').pop();
    if(url.origin!==origin)return route.abort();
    if(url.pathname===path)return route.fulfill({
      body:html(url.searchParams.get('order')??'ace'),contentType:'text/html',
      headers:{'X-Kulturhus-Page':'manager-v1'}
    });
    if(scripts.includes(name))return route.fulfill({
      body:readFileSync(new URL('../public/'+name,import.meta.url)),contentType:'text/javascript'
    });
    if(!files.includes(name))return route.abort();
    counts[name]=(counts[name]??0)+1;
    if(name==='g.css'){seen();await paused;}
    return route.fulfill({body:`main { --last: ${name[0]}; }`,contentType:'text/css'});
  });
  await page.goto(origin+path+'?view=finance');
  const navigate=order=>page.evaluate(value=>window.KulturhusNavigation.navigate('?view=finance&order='+value),order);
  async function check(order){
    const expected=[...new Set(order)].join('');
    const actual=await page.evaluate(()=>{
      const active=Array.from(document.querySelectorAll('head link[rel=stylesheet]'))
        .filter(link=>link.media!=='not all').map(link=>new URL(link.href).pathname.split('/').pop()[0]).join('');
      return [document.title,active,getComputedStyle(document.querySelector('main')).getPropertyValue('--last').trim()];
    });
    assert.deepEqual(actual,[order,expected,expected.at(-1)??'']);
  }
  await check('ace');
  assert.equal(await navigate('bacde'),true);
  await check('bacde');
  for(const name of ['a','b','c','d','e'])assert.equal(counts[name+'.css'],1,'keep shared sheet '+name);
  for(const order of ['badce','abcdef','ffc','ace','eac','ceab','ace','abcde','','b','abcde']){
    assert.equal(await navigate(order),true);
    await check(order);
  }
  // Start a switch, keep its extra sheet in flight and supersede it with
  // a page that needs only the already active styles. No network delay is required.
  const slow=navigate('gabcde');
  let timer;
  const deadline=new Promise((_,reject)=>{
    timer=setTimeout(()=>reject(new Error('Superseded navigation still waiting for a stylesheet')),5000);
  });
  try{
    await Promise.race([pending,deadline]);
    await check('abcde');
    const start=performance.now();
    assert.equal(await Promise.race([navigate('abcde'),deadline]),true);
    assert.equal(await Promise.race([slow,deadline]),false);
    await check('abcde');
    assert.equal(await page.locator('#main[aria-busy=true]').count(),0);
    console.log(JSON.stringify({cancelledSwitchMs:Math.round(performance.now()-start)}));
  }finally{clearTimeout(timer);release();}
  assert.equal(await navigate('gabcde'),true);
  await check('gabcde');
  for(const [view,event,inside,expected] of [
    ['calendar','one',true,'fetch'],['calendar','other',true,'document'],
    ['finance','one',true,'document'],['calendar','one',false,'document']
  ]){
    await page.goto(origin+path+'?view=calendar');
    await page.evaluate(({view,event,inside})=>{
      const list=document.createElement('aside'),link=document.createElement('a');
      if(inside)list.dataset.calendarUpcoming='';
      link.dataset.calendarUpcomingEvent='one';
      link.href='?view='+view+'&event='+event;
      link.textContent='Termin öffnen';
      list.append(link);document.querySelector('main').append(list);
    },{view,event,inside});
    const [request]=await Promise.all([
      page.waitForRequest(r=>new URL(r.url()).searchParams.has('event')),
      page.getByRole('link',{name:'Termin öffnen'}).click()
    ]);
    assert.equal(request.resourceType(),expected);
    await page.waitForURL(u=>u.searchParams.get('event')===event);
    await page.locator('[data-calendar-upcoming-event]').waitFor({state:'detached'});
  }
  for(const [view,event,inside,expected] of [
    ['gema','one',true,'fetch'],['gema','other',true,'document'],
    ['finance','one',true,'document'],['gema','one',false,'document']
  ]){
    await page.goto(origin+path+'?view=gema');
    await page.evaluate(({view,event,inside})=>{
      const list=document.createElement('aside'),link=document.createElement('a');
      if(inside)list.dataset.gemaOverview='';
      link.dataset.gemaEvent='one';
      link.href='?view='+view+'&event='+event;
      link.textContent='Termin öffnen';
      list.append(link);document.querySelector('main').append(list);
    },{view,event,inside});
    const [request]=await Promise.all([
      page.waitForRequest(r=>new URL(r.url()).searchParams.has('event')),
      page.getByRole('link',{name:'Termin öffnen'}).click()
    ]);
    assert.equal(request.resourceType(),expected);
    await page.waitForURL(u=>u.searchParams.get('event')===event);
    await page.locator('[data-gema-event]').waitFor({state:'detached'});
  }
  assert.deepEqual(errors,[]);
  console.log('PASS manager stylesheet reuse, cascade, interrupted navigation and retry');
}finally{release();await browser.close();}
