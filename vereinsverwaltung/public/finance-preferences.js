window.KulturhusPage.register('finance-preferences', pageContext => {
'use strict';
(() => {
 for(const box of document.querySelectorAll('[data-account-preference]')){
  if(box.dataset.preferenceReady)continue;box.dataset.preferenceReady='1';
  const byCode=new Map(),pending=new Set();
  const hidden=box.querySelector('[data-account-codes]'),mode=box.querySelector('[data-account-mode]'),body=box.querySelector('[data-account-selection]'),picker=box.querySelector('[data-account-picker]'),list=box.querySelector('[data-account-selected]'),count=box.querySelector('[data-account-count]'),more=box.querySelector('[data-account-more]'),group=box.querySelector('[data-account-group]');
  const chosen=new Set(hidden.value.split(',').filter(Boolean));let limit=25;
  const feedback=box.querySelector('[data-account-feedback]'),actions=box.querySelector('.finance-preference-bulk');
  let timer,search,bulkBusy=false,disposed=false;
  const controller=new AbortController();
  pageContext.cleanup(()=>{disposed=true;clearTimeout(timer);controller.abort();search?.abort();});
  async function load(params,signal=controller.signal){
   const url=new URL(location.href);
   url.search=new URLSearchParams({view:'settings',section:'finance_preferences',account_list:box.dataset.year,...params});
   const response=await fetch(url,{signal,headers:{Accept:'application/json'},cache:'no-store'});
   if(!response.ok)throw new Error();
   const data=await response.json();
   if(!Array.isArray(data))throw new Error();
   return data;
  }
  function failed(error){
   if(!disposed&&error.name!=='AbortError')feedback.textContent='Konten konnten nicht geladen werden. Bitte erneut versuchen.';
  }
  function labels(codes){
   const missing=codes.filter(code=>!byCode.has(code)&&!pending.has(code));
   for(let i=0;i<missing.length;i+=50){
    const part=missing.slice(i,i+50);part.forEach(code=>pending.add(code));
    load({codes:part.join(',')}).then(rows=>{
     if(disposed)return;
     part.forEach(code=>byCode.set(code,null));rows.forEach(row=>byCode.set(row.code,row));render();
    }).catch(failed).finally(()=>part.forEach(code=>pending.delete(code)));
   }
  }
  function render(){
   const codes=Array.from(chosen).sort();hidden.value=codes.join(',');body.hidden=mode.value!=='selection';list.replaceChildren();
   count.textContent=codes.length?`${codes.length} Steuerkonten ausgewählt. Änderungen werden erst mit „Finanz-Vorauswahl speichern“ übernommen.`:'Noch keine Steuerkonten ausgewählt. Suchen Sie ein Konto oder fügen Sie einen Bereich hinzu.';
   if(body.hidden||!box.open)return;
   labels(codes.slice(0,limit));
   for(const code of codes.slice(0,limit)){const row=byCode.get(code),li=document.createElement('li'),label=document.createElement('span'),button=document.createElement('button');label.textContent=code+' · '+(row?.name||(byCode.has(code)?'Nicht mehr verfügbar – Auswahl prüfen':'Wird geladen …'))+(row&&!row.active?' (inaktiv)':'');button.type='button';button.className='secondary';button.textContent='Entfernen';button.setAttribute('aria-label','Steuerkonto '+code+' entfernen');button.addEventListener('click',()=>{chosen.delete(code);render();});li.append(label,button);list.append(li);}
   more.hidden=codes.length<=limit;
  }
  mode.addEventListener('change',render);
  box.addEventListener('toggle',render);
  function filter(value){
   clearTimeout(timer);search?.abort();search=new AbortController();
   const signal=search.signal;
   picker.replaceChildren(picker.options[0]);
   feedback.textContent='Konten werden gesucht …';
   timer=setTimeout(async()=>{
    try{
     const rows=await load({q:value.trim().slice(0,100)},signal);
     if(signal.aborted||disposed)return;
     for(const row of rows){byCode.set(row.code,row);picker.add(new Option(row.code+' · '+row.name,row.code));}
     feedback.textContent=rows.length===100?'Erste 100 Treffer. Bitte die Suche eingrenzen.':(rows.length?'':'Kein passendes Konto gefunden.');
    }catch(error){failed(error);}
   },200);
  }
  const inputEvent=event=>{if(event.target.matches('[data-select-search-input]')&&event.target.nextElementSibling===picker)filter(event.type==='focusin'?'':event.target.value);};
  body.addEventListener('input',inputEvent);body.addEventListener('focusin',inputEvent);
  picker.addEventListener('change',()=>{if(picker.value){chosen.add(picker.value);picker.value='';render();picker.dispatchEvent(new Event('change',{bubbles:true}));}});
  async function bulk(add){
   if(bulkBusy)return;
   bulkBusy=true;const key=group.value;
   actions.querySelectorAll('button,select').forEach(el=>el.disabled=true);
   try{
    const rows=await load({bulk:key});if(disposed)return;
    for(const row of rows){if(!add)chosen.delete(row.code);else if(row.active)chosen.add(row.code);}
    if(!add){if(!key)chosen.clear();limit=25;}
    feedback.textContent='';render();
   }catch(error){failed(error);}
   finally{bulkBusy=false;actions.querySelectorAll('button,select').forEach(el=>el.disabled=false);}
  }
  box.querySelector('[data-account-add-group]').addEventListener('click',()=>bulk(true));
  box.querySelector('[data-account-remove-group]').addEventListener('click',()=>bulk(false));
  box.closest('form').addEventListener('submit',event=>{if(bulkBusy){event.preventDefault();feedback.textContent='Bitte warten, bis der Kontenbereich geladen wurde.';}});
  more.addEventListener('click',()=>{limit+=25;render();});render();
 }
})();
});
