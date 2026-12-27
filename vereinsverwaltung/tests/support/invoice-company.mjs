export async function showCompanyOptions(form){
 const options=form.locator('details[data-invoice-company-options]');
 if(!(await options.count()))return form;
 if(await options.getAttribute('open')===null)await options.locator('summary').click();
 return options;
}
