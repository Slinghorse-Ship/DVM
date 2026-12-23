/* All mutation/review steps also work with scripts disabled. */
window.KulturhusPage.register('roles-native', () => {
 'use strict';
 for (const form of document.querySelectorAll('[data-native-role-editor]')) {
  const groups=[...form.querySelectorAll('[data-menu-group]')];
  for(const group of groups){
   const bulk=group.querySelector('.role-menu-bulk');
   const count=group.querySelector('[data-menu-count]');
   const update=()=>{
    const n=[...group.querySelectorAll('select')].filter(s=>s.value!=='inherit').length;
    count.textContent=n?'('+n+')':'';
   };
   group.addEventListener('change',update);
   bulk.hidden=false;
   for(const button of bulk.querySelectorAll('[data-menu-set]'))button.addEventListener('click',()=>{
    const sections=group.dataset.menuGroup==='finance'?groups.filter(g=>['finance','tax'].includes(g.dataset.menuGroup)):[group];
    for(const section of sections){
     for(const select of section.querySelectorAll('select'))select.value=button.dataset.menuSet;
     section.dispatchEvent(new Event('change',{bubbles:true}));
    }
   });
  }
  const custom=form.querySelector('[name="role_input[data][website_custom]"]');
  const status=form.querySelector('[data-native-role-status]');
  if (!custom||!status) continue;
  const describe=()=>{status.textContent=custom.value==='1'?status.dataset.custom:status.dataset.default;};
  for(const field of form.querySelectorAll('select[name^="role_input[data][website_levels]"]'))field.addEventListener('change',()=>{custom.value='1';describe();});
  custom.addEventListener('change',describe);describe();
 }
});
