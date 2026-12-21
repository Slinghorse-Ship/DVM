window.KulturhusPage.register('statement-history', ctx=>{
 const panel=document.querySelector('[data-statement-history]');
 if(!panel)return;
 const q=selector=>panel.querySelector(selector);
 const form=q('form'),fields=form.elements,body=q('tbody'),files=q('[type=file]'),check=q('[data-check]'),save=q('[data-save]'),confirm=q('[data-confirm]');
 const report=text=>{q('[data-progress]').textContent=text;};
 const euro=cents=>(cents/100).toLocaleString('de-DE',{style:'currency',currency:'EUR'});
 const rows=()=>Array.from(body.rows,tr=>Object.fromEntries(Array.from(tr.querySelectorAll('input'),input=>[input.dataset.key,input.value.trim()])));
 let token='',busy=false;
 function reset(){
  const option=fields.account.selectedOptions[0];
  fields.until.value=fields.from.max=option.dataset.end;
  q('[data-boundary]').textContent='Ergänzt den Zeitraum bis einschließlich '+fields.until.value.split('-').reverse().join('.')+'. Der Schlusssaldo muss '+euro(Number(option.dataset.cents))+' betragen.';
  body.replaceChildren();q('[data-review]').hidden=q('[data-original]').hidden=true;
  q('pre').textContent='';report('');
  for(const name of ['iban','from','opening','closing'])fields[name].value='';
 }
 function invalidate(){
  token='';save.disabled=true;confirm.checked=false;q('[data-final]').hidden=true;q('[data-result]').textContent='';
  const values=rows();
  const sum=values.reduce((s,row)=>s+(/^-?\d{1,10}([,.]\d{1,2})?$/.test(row.amount)?Math.round(Number(row.amount.replace(',','.'))*100):NaN),0);
  q('[data-sum]').textContent=values.length+' Umsätze · '+(Number.isFinite(sum)?'Summe '+euro(sum):'Beträge ergänzen');
 }
 function add(row={},source='Manuell'){
  if(body.rows.length>=500)throw Error('Bitte kleinere Zeiträume mit höchstens 500 Umsätzen wählen.');
  const tr=body.insertRow();
  tr.insertCell().textContent=source;
  for(const [key,label,max] of [['date','Buchungstag',10],['amount','Betrag',20],['party','Gegenpartei',200],['text','Verwendungszweck',500]]){
   const input=document.createElement('input');
   input.className='form-control';input.type=key==='date'?'date':'text';
   input.dataset.key=key;input.setAttribute('aria-label',label);
   if(key==='date')input.max=fields.until.value;
   input.value=row[key]||'';input.maxLength=max;input.required=key!=='party';
   tr.insertCell().append(input);
  }
  const remove=document.createElement('button');remove.type='button';remove.textContent='Entfernen';remove.className='btn btn-outline theme-secondary';
  remove.onclick=()=>{tr.remove();invalidate();};tr.insertCell().append(remove);
 }
 form.onsubmit=event=>event.preventDefault();
 fields.account.onchange=reset;
 files.onchange=reset;
 form.oninput=event=>{if(event.target!==confirm)invalidate();};
 confirm.onchange=()=>{save.disabled=!confirm.checked||!token;};
 q('[data-add]').onclick=()=>{if(body.rows.length<500){add();invalidate();body.rows[body.rows.length-1].querySelector('input').focus();}};
 reset();
 q('[data-read]').onclick=async()=>{
  if(busy)return;
  reset();
  const list=Array.from(files.files);
  if(!list.length||list.length>20||list.some(f=>f.size>16*1024*1024)||list.reduce((s,f)=>s+f.size,0)>64*1024*1024)return report('Bitte 1 bis 20 Dateien auswählen. Maximal 16 MB pro Datei und 64 MB insgesamt.');
  busy=true;
  fields.account.disabled=files.disabled=fields.year.disabled=q('[data-read]').disabled=true;
  let skipped=0,empty=0;
  const accounts=new Set();
  try{
   const {readStatements}=await import('./statement-reader.mjs');
   await readStatements(list,fields.year.value,report,(source,items,raw)=>{
    if(!items.length)empty++;
    q('pre').append(document.createTextNode(source+'\n'+raw.slice(0,60000)+'\n\n'));
    for(const row of items){
     if(row.iban)accounts.add(row.iban.replace(/\s+/g,'').toUpperCase());
     if(row.date>fields.until.value){skipped++;continue;}
     add(row,source);
    }
   });
   if(accounts.size>1)throw Error('Verschiedene Konten erkannt. Bitte Auszüge getrennt einlesen.');
   if(accounts.size)fields.iban.value=[...accounts][0];
   q('[data-review]').hidden=q('[data-original]').hidden=false;
   report(body.rows.length+' Vorschläge · '+skipped+' neuere Zeilen ausgelassen.'+(empty?' Ohne erkannte Zeilen auf '+empty+' Seiten oder Tabellen. Bitte Original prüfen.':''));
   invalidate();
  }catch(e){reset();report('Einlesen abgebrochen. '+e.message);}
  finally{busy=false;fields.account.disabled=files.disabled=fields.year.disabled=q('[data-read]').disabled=false;}
 };
 async function submit(commit){
  if(busy||!form.reportValidity()||(commit&&(!token||!confirm.checked)))return;
  const payload=Object.fromEntries(['account','from','until','iban','opening','closing'].map(name=>[name,fields[name].value.trim()]));
  payload.rows=rows();
  const params=new URLSearchParams({action:commit?'statement-commit':'statement-preview',csrf:fields.csrf.value,statement:JSON.stringify(payload),review:token,confirmed:confirm.checked?'yes':''});
  busy=true;form.inert=true;invalidate();q('[data-result]').textContent='Prüfung läuft …';
  try{
   const response=await ctx.fetch('?view=settings&section=bank',{method:'POST',body:params});
   const result=await response.json();
   if(!response.ok||result.error)throw Error(result.error||'Bitte neu anmelden.');
   if(commit){
    form.replaceChildren();
    const link=document.createElement('a');link.href='?view=finance&tab=bank&account='+encodeURIComponent(payload.account);link.textContent='Zu Bank & Kasse';
    form.append(result.count+' Umsätze übernommen. Der aktuelle Buchsaldo ist unverändert. ',link);return;
   }
   token=result.token;
   q('[data-result]').textContent=result.name+' · '+result.count+' Umsätze · '+euro(result.opening)+' + ('+euro(result.sum)+') = '+euro(result.closing)+'. Aktueller Buchsaldo bleibt gleich.';
   q('[data-final]').hidden=false;
  }catch(e){q('[data-result]').textContent=e instanceof SyntaxError?'Keine Bestätigung erhalten. Bitte vor erneutem Versuch den Kontostand prüfen.':e.message;}
  finally{form.inert=false;busy=false;}
 }
 check.onclick=()=>submit(false);save.onclick=()=>submit(true);
});
