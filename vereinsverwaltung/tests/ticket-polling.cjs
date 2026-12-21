const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync("native/Web/assets/tickets.js","utf8");
const tab=(hidden=false)=>{
 const timers=new Map(), listeners=[],order={dataset:{ticketOrder:'awaiting_payment'},isConnected:true};
 const state={requests:0,reloads:0,status:'awaiting_payment',timers};
 const document={hidden,querySelector:()=>order,addEventListener:(name,fn)=>{if(name==='visibilitychange')listeners.push(fn)}};
 let seq=0;
 vm.runInNewContext(source,{
 document,window:{addEventListener(){}},URL,AbortController,location:{href:"https://example.invalid/tickets/order?access=fixture",reload(){state.reloads++}},
 setTimeout:(f,ms)=>{timers.set(++seq,{f,ms});return seq},clearTimeout:id=>timers.delete(id),
 fetch:async(url,opts)=>{
   state.requests++;state.url=url;state.options=opts;
   if(state.wait) await state.wait;
   if(state.offline)throw new Error('offline');
   return {ok:!state.code,status:state.code||200,json:async()=>({status:state.status})}
 }});
 state.hide=hidden=>{document.hidden=hidden;listeners.forEach(f=>f())};
 state.tick=()=>{assert.equal(timers.size,1);const [id,t]=timers.entries().next().value;timers.delete(id);return t.f()};
 return state;
};
(async()=>{
 const t=tab(true);assert.equal(t.timers.size,0);
 t.hide(false);t.hide(false);await t.tick();assert.equal(t.requests,1);
 assert.equal(t.url.searchParams.get("ticket_status"),'1');assert.equal(t.url.searchParams.get("access"),'fixture');assert.equal(t.options.mode,'same-origin');
 t.hide(true);assert.equal(t.timers.size,0);t.hide(false);
 let ready;t.wait=new Promise(resolve=>ready=resolve);const inFlight=t.tick();
 t.hide(true);t.hide(false);ready();await inFlight;
 t.offline=true;await t.tick();t.offline=false;t.status='paid';await t.tick();
 assert.equal(t.reloads,1);t.hide(false);assert.equal(t.timers.size,0);
 const expired=tab();expired.code=404;await expired.tick();assert.equal(expired.timers.size,0);
 const long=tab();for(let i=0;i<60;i++)await long.tick();
 long.hide(true);long.hide(false);assert.equal(long.requests,60);assert.equal(long.timers.size,0);
 console.log('PASS ticket polling, tab visibility, overlap, retry, status change, denied token and request limit');
})().catch(err=>{console.error(err);process.exitCode=1});
