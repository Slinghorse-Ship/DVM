// Follow the same tariff overview, draft and approval flow as the manager.
export async function assignment(page, fixture, check, start, end) {
 const {rate,last}=fixture.data;
 await page.goto(fixture.origin+'/vereinsverwaltung/?view=settings&tab=services');
 await page.locator('[data-tariff-assignment-link]').click();
 await page.locator('[data-assignment-new]').click();
 const form=page.locator('[data-assignment-edit]');
 await form.waitFor();
 const field=name=>form.locator('[name="data['+name+']"]');
 await field('start').fill(start);
 await field('end').fill(end);
 const source=name=>form.locator('[data-assignment-source="'+name+'"]');
 const contact=source('contact');
 const rows=contact.locator('[data-assignment-source-row=contact]');
 const button=intent=>form.locator('button[name=assignment_intent][value="'+intent+'"]');
 async function submit(intent,expected=200){
  const target=intent==='accept'?page.locator('[data-assignment-accept]').getByRole('button').first():button(intent);
  const [response]=await Promise.all([
   page.waitForResponse(r=>r.request().method()==='POST'&&r.url().startsWith(fixture.origin+'/vereinsverwaltung/')),
   page.waitForNavigation({waitUntil:'load'}),target.click()
  ]);
  if(intent!=='accept'){
   await form.waitFor();
   await page.waitForFunction(()=>!document.getElementById('main')?.hasAttribute('aria-busy'));
   await rows.first().waitFor({state:'attached'});
   console.log(intent.split(':')[0],response.status(),await rows.count(),await held(),await selected(),await page.evaluate(()=>document.readyState));
  }
  check([expected].flat().includes(response.status()),intent.split(':')[0]+' returned '+response.status());
 }
 async function openContacts(){
  const details=contact.locator('details');
  if(!await details.evaluate(el=>el.open))await details.locator('summary').click();
 }
 const held=async()=>await source('catalog').locator('code').first().innerText()===rate&&
  await field('start').inputValue()===start&&await field('end').inputValue()===end;
 const selected=async()=>await contact.locator('code').first().innerText()===last&&
  (await contact.locator('[data-assignment-selected]').innerText()).includes('100%_!');
 await submit('catalog-select:'+rate);

 check(await rows.count()===6&&/1003\s*·\s*Seite 1 \/ 168/.test(await contact.innerText()),'all 1003 contacts in six-row pages');
 const query=contact.locator('[name=assignment_contact_query]');
 await query.fill('100%_!');
 await submit('contact-search');
 check(await rows.count()===1&&await held(),'literal lookup retains service and both dates');
 await submit('contact-select:'+last);
 await openContacts();
 await query.fill('');
 await submit('contact-search');
 check(await selected()&&await rows.count()===6&&await button('contact-select:'+last).count()===0,'selected contact retained outside first page');
 await openContacts();
 await contact.locator('[name=assignment_contact_page]').fill('168');
 await submit('contact-page');
 await openContacts();
 check(await rows.count()===1&&await button('contact-select:'+last).isVisible()&&await selected()&&await held(),'last page keeps exact selection and dates');
 return {submit,held,selected,search:button('contact-search')};
}
