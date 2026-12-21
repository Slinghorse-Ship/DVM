'use strict';
window.KulturhusPage.register('dues-payment',()=>{
for (const form of document.querySelectorAll('form[data-dues-payment]')) {
 const fields=form.elements, payer=fields.payer_choice, year=fields.dues_year;
 const amount=fields.dues_amount, partial=fields.partial_dues, confirm=fields.confirm_dues;
 const note=form.querySelector('[data-dues-note]'), remaining=Number(form.dataset.duesPayment);
 const euro=n=>(n/100).toLocaleString('de-DE',{style:'currency',currency:'EUR'});
 const statusLabels = new Map(Array.from(payer.querySelectorAll('option[data-status-label]'),opt=>[opt,opt.textContent]));
 function filterYear(){
  const previous=payer.value;
  for(const [opt,text] of statusLabels){
   const label=year.value===form.dataset.hintYear?text:text.slice(0,-opt.dataset.statusLabel.length);
   if(opt.textContent!==label)opt.textContent=label;
  }
  for(const opt of payer.options){
   if(!opt.value)continue;
   const valid=!year.value || JSON.parse(opt.dataset.periods).some(([a,b])=>a<=Number(year.value)&&b>=Number(year.value));
   if(!valid&&opt.selected)payer.value='';
   opt.hidden=opt.disabled=!valid;
  }
  if(previous&&!payer.value)payer.dispatchEvent(new Event('change',{bubbles:true}));
 }
 filterYear();
 function check(suggest) {
  const choice=payer.selectedOptions[0], rate=Number(choice?.dataset.rate);
  const known=choice && year.value===form.dataset.hintYear && choice.dataset.open!==undefined;
  const open=known?Number(choice.dataset.open):rate;
  const paid=known && open===0;
  if(suggest && rate>0 && !paid) amount.value=(Math.min(remaining,open)/100).toFixed(2).replace('.',',');
  const cents=/^\d+([,.]\d{1,2})?$/.test(amount.value.trim())?Math.round(Number(amount.value.replace(',','.'))*100):NaN;
  const split=!!rate && !paid && cents>0 && cents<=remaining && cents<=open && (cents!==remaining || cents!==open);
  confirm.checked=false;
  partial.checked=false;
  partial.closest('label').hidden=!split;
  partial.required=split;
  const error=!rate?'':paid?'Für dieses Jahr bereits bezahlt. Bitte Jahr und Beleg prüfen.':
   !(cents>0) || cents>remaining || cents>open?'Betrag prüfen. Er darf den offenen Betrag nicht übersteigen.':'';
  amount.setCustomValidity(error);
  note.dataset.state=error?'error':'info';
  note.textContent=!rate?'Wähle die zahlende Person für dieses Jahr.':error || [
   year.value!==form.dataset.hintYear?'Jahr geändert. Prüfe, ob der Beitrag für dieses Jahr schon bezahlt ist.':'',
   choice.dataset.payer+' · Beitrag '+year.value+' · '+euro(cents)+'.',
   remaining>cents?'Noch '+euro(remaining-cents)+' aus der Überweisung zuordnen. Eine Spende setzt eine ausdrückliche Bestimmung voraus.':'',
   open>cents?'Vom Beitrag bleiben '+euro(open-cents)+' offen.':''
  ].join(' ');
 }
 payer.addEventListener('change',()=>check(true));
 year.addEventListener('input',()=>{filterYear();check(true);});
 amount.addEventListener('input',()=>check(false));
 partial.addEventListener('change',()=>{confirm.checked=false;});
 check(false);
}
for (const details of document.querySelectorAll('[data-past-dues]')) {
 const fields=details.querySelector('form').elements, panel=details.querySelector('[data-past-new]');
 const sync=()=>{
  if (!panel) return;
  const create=fields.past_payer.value==='new';
  panel.open=create;
  for(const input of panel.querySelectorAll('input'))input.disabled=!create;
  fields.former_name.required=create;
  const yearOnly=create&&fields.exit_year_confirmed.checked;
  for(const date of [fields.former_start,fields.former_end]){
   date.disabled=!create||yearOnly;
   date.required=create&&!yearOnly;
  }
 };
 details.addEventListener('change',event=>{
  if(event.target!==fields.confirm_past)fields.confirm_past.checked=false;
  if(event.target===fields.past_payer||event.target===fields.exit_year_confirmed)sync();
 });
 sync();
}
});
