import fs from 'node:fs';
import assert from 'node:assert/strict';
const fixture=JSON.parse(fs.readFileSync(0,'utf8'));
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});
const origin=fixture.origins.front;
const url=origin+'/vereinsverwaltung/';
const office=url+'?view=finance&tab=reports&treasury=1&year=2024';
const portal=url+'?view=portal&tab=documents&treasury=1&year=2024';
async function session(role,client){
    const c=await browser.newContext({viewport:{width:360,height:880},serviceWorkers:'block',
        extraHTTPHeaders:{'X-Owned-Finance-Help-Client':String(client)}});
    await c.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():r.abort());
    const p=await c.newPage();
    p.setDefaultTimeout(9000);
    await p.goto(origin+'/login');
    await p.locator('[name=email]').fill(fixture.accounts[role].email);
    await p.locator('[name=password]').fill(fixture.password);
    await Promise.all([p.waitForURL(u=>u.pathname==='/vereinsverwaltung/'),p.getByRole('button',{name:/Anmelden und Vereinsmanager öffnen|Sign in and open club manager/}).click()]);
    return p;
}
async function decide(page,op){
    const button=page.locator('.treasury button[value="'+op+'"]');
    const form=button.locator('xpath=ancestor::form');
    if(await form.locator('[name=confirm]').count())await form.locator('[name=confirm]').check();
    const [response]=await Promise.all([page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('treasury=')),button.click()]);
    assert.equal(response.status(),303,'confirmed '+op+' returned '+response.status());
    await page.waitForLoadState('domcontentloaded');
}
try{
    const admin=await session('admin',41);
    await admin.goto(office);
    await admin.locator('.treasury [data-balance]').first().fill('3,00');
    await admin.locator('.treasury [name=place]').fill('Oldenburg');
    await admin.locator('.treasury [name=first]').selectOption('own-list-reader');
    await admin.locator('.treasury [name=explain]').fill('Nur intern ansehen');
    await decide(admin,'save');
    await admin.reload();
    assert.equal(await admin.locator('.treasury [name=place]').inputValue(),'Oldenburg');
    await decide(admin,'submit');
    const reviewer=await session('reader',42);
    await reviewer.goto(portal);
    await decide(reviewer,'check');
    await admin.goto(office);
    await decide(admin,'approve');
    await admin.goto(office);
    await decide(admin,'publish');
    await reviewer.goto(portal);
    const link=reviewer.locator('.treasury a[href*="treasury_file=member"]');
    assert.equal(await link.count(),1);
    assert.ok(!(await reviewer.locator('.treasury').innerText()).includes('Nur intern ansehen'));
    const pdf=await reviewer.context().request.get(new URL(await link.getAttribute('href'),origin).href);
    assert.equal((await pdf.body()).subarray(0,5).toString(),'%PDF-');
    console.log('PASS mobile save, review, personal approval, portal publication and scoped PDF download');
} finally { await browser.close(); }
