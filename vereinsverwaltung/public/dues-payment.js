'use strict';
window.KulturhusPage.register('dues-payment',()=>{
for (const form of document.querySelectorAll('form[data-dues-payment]')) {
 const fields=form.elements, payer=fields.payer_choice, year=fields.dues_year;
 const amount=fields.dues_amount, partial=fields.partial_dues, confirm=fields.confirm_dues;
 const note=form.querySelector('[data-dues-note]'), remaining=Number(form.dataset.duesPayment);
 const euro=n=>(n/100).toLocaleString('de-DE',{style:'currency',currency:'EUR'});
 function filterYear(){
  for(const opt of payer.options){
   if(!opt.value)continue;
   const valid=!year.value || JSON.parse(opt.dataset.periods).some(([a,b])=>a<=Number(year.value)&&b>=Number(year.value));
   opt.hidden=opt.disabled=!valid;
   if(!valid&&opt.selected)payer.value='';
  }
 }
 filterYear();
 function check(suggest) {
  const choice=payer.selectedOptions[0], rate=Number(choice?.dataset.rate);
  const known=choice && year.value===form.dataset.hintYear && choice.dataset.open!==undefined;
  const open=known?Number(choice.dataset.open):rate;
  const paid=known && open===0;
  if(suggest && rate>0 && !paid) amount.value=(Math.min(remaining,open)/100).toFixed(2).replace('.',',');
  const cents=/^\d+([,.]\d{1,2})?$/.test(amount.value.trim())?Math.round(Number(amount.value.replace(',','.'))*100):NaN;
  const split=!paid && (cents!==remaining || cents!==open);
  confirm.checked=false;
  partial.checked=false;
  partial.closest('label').hidden=!split;
  partial.required=split;
  const error=paid?'Für dieses Jahr bereits bezahlt. Bitte Jahr und Beleg prüfen.':
   !(cents>0) || cents>remaining || cents>open?'Betrag prüfen. Er darf den offenen Betrag nicht übersteigen.':'';
  amount.setCustomValidity(error);
  note.textContent=!rate?'':error || [
   'Für den Beitrag '+euro(cents)+'.',
   remaining>cents?'Noch '+euro(remaining-cents)+' aus der Überweisung zuordnen. Eine Spende setzt eine ausdrückliche Bestimmung voraus.':'',
   open>cents?'Vom Beitrag bleiben '+euro(open-cents)+' offen.':''
  ].join(' ');
 }
 payer.addEventListener('change',()=>check(true));
 year.addEventListener('input',()=>{filterYear();check(true);});
 amount.addEventListener('input',()=>check(false));
 partial.addEventListener('change',()=>{confirm.checked=false;});
 if(payer.value)check(false);
}
});
