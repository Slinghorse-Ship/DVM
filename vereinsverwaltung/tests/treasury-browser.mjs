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
async function compareJournal(){
    const results=[];
    for(const [role,route,client] of [['office',office,43],['auditor',portal,44]]){
        const page=await session(role,client);
        const view=page.locator('[data-review-journal]');
        const rows=view.locator('[data-bank-journal-row]');
        const account=view.locator('select[name=account]');
        const snapshots=[];
        await page.goto(route);
        assert.equal(await view.getAttribute('data-review-journal'),'submitted');
        assert.equal(await view.locator('form[method=post],a[href*=quick_match]').count(),0);
        assert.equal(await view.locator('[data-review-change]').count(),1);
        assert.equal(await rows.count(),1);
        assert.match(await rows.innerText(),/20,00/);
        assert.match(await rows.locator('a').first().innerText(),/Beleg.*20,00/);
        const original=view.locator('[data-review-original]');
        assert.equal(await original.count(),1);
        const download=await page.context().request.get(new URL(await original.getAttribute('href'),page.url()).href);
        assert.equal(download.status(),200);
        assert.equal(await download.text(),'Version 1');
        assert.match(await account.innerText(),/Girokonto.*95,00/);
        assert.match(await account.innerText(),/Vereinskasse.*10,00/);
        assert.ok(await page.locator('.treasury').evaluate(el=>el.scrollWidth<=el.clientWidth+1));
        snapshots.push(await view.innerText(),await page.locator('#auswertungen').innerText());
        if(process.env.DVM_REVIEW_CAPTURE)await view.screenshot({path:process.env.DVM_REVIEW_CAPTURE+'/'+role+'-submitted.png'});
        if(role==='auditor'){
            const target=await rows.locator('a').first().getAttribute('href');
            assert.match(target,/^#entry-/);
            assert.match(await page.locator(target).innerText(),/20,00/);
            assert.deepEqual(await page.locator('.tr-top select[name=year] option').allTextContents().then(a=>a.map(x=>x.trim().slice(0,4))),['2024']);
            assert.equal(await page.locator('.treasury form[method=post]').count(),0);
        }
        await view.getByText('Aktuelle Umsätze',{exact:true}).click();
        await page.waitForURL(/journal=current/);
        assert.equal(await rows.count(),2);
        assert.equal(await original.count(),2);
        assert.match(await account.innerText(),/Girokonto.*102,25/);
        assert.match(await rows.first().innerText(),/Nach Einreichung/);
        snapshots.push(await view.innerText());
        if(process.env.DVM_REVIEW_CAPTURE)await view.screenshot({path:process.env.DVM_REVIEW_CAPTURE+'/'+role+'-current.png'});
        const bank=(await account.locator('option').filter({hasText:'Girokonto'}).getAttribute('value'));
        await account.selectOption(bank);
        await view.locator('[name=bank_direction]').selectOption('income');
        await view.locator('[name=assignment]').selectOption('open');
        for(const [name,value] of Object.entries({bank_q:'Einreichung',bank_amount:'7,25',bank_from:'2024-11-30',bank_to:'2024-11-30'}))
            await view.locator('[name='+name+']').fill(value);
        await view.locator('[data-bank-journal-submit]').click();
        await page.waitForURL(/bank_amount=/);
        assert.equal(await rows.count(),1);
        assert.match(await rows.innerText(),/7,25/);
        snapshots.push(await view.innerText());
        await view.getByText('Eingereichte Umsätze',{exact:true}).click();
        await page.waitForURL(/journal=submitted/);
        assert.equal(await rows.count(),0);
        assert.equal(await view.locator('[data-bank-journal-empty]').count(),1);
        if(role==='auditor'){
            await page.goto(portal.replace('year=2024','year=2023')+'&journal=current');
            assert.equal(await view.count(),0);
            await page.goto(url+'?view=portal&tab=changes');
            const csrf=await page.locator('input[name=csrf]').first().inputValue();
            const bankUrl=url+'?view=finance&tab=bank';
            const denied=await page.context().request.post(bankUrl,{form:{csrf,action:'auto-match',account:bank},maxRedirects:0});
            assert.equal(denied.status(),403);
            await page.goto(bankUrl);
            assert.equal(await page.locator('[data-bank-journal]').count(),0);
        }
        results.push(snapshots);
        await page.context().close();
    }
    assert.deepEqual(...results);
    console.log('PASS treasurer and assigned member share frozen and current Bank & Kasse, filters, receipts, cash, year and read-only boundaries');
}
try{
    await compareJournal();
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
    assert.equal(await reviewer.locator('.treasury form[method=post]').count(),0);
    await reviewer.locator('[data-audit]').waitFor();
    const bon=reviewer.locator('[data-audit] details[id^=bon-]').filter({hasText:'year-proof'});
    assert.match(await bon.locator('summary').innerText(),/2024-01-01 00:10:00 CET/);
    await bon.locator('summary').click();
    const shiftTarget=await bon.locator('a').getAttribute('href');
    assert.match(shiftTarget,/^#shift-[0-9a-f]+$/);
    await bon.locator('a').click();
    const closing=reviewer.locator(shiftTarget);
    assert.match(await closing.locator('summary').innerText(),/2024-01-01 00:30:00 CET/);
    assert.equal(await closing.locator('a').getAttribute('href'),'#'+await bon.getAttribute('id'));
    console.log('PASS payment and closing after Berlin midnight with reciprocal links');
    const pages=reviewer.locator('[data-receipt-pages]').first();
    const receipts=reviewer.locator('[data-audit] details[id^=bon-]');
    assert.equal(await receipts.count(),100);
    assert.match(await pages.innerText(),/Bons 1 bis 100 von 102/);
    await pages.locator('[rel=next]').click();
    await reviewer.waitForURL(/bon_page=2#kassenbons/);
    assert.equal(await receipts.count(),2);
    assert.match(await receipts.first().innerText(),/page-100/);
    assert.match(await receipts.last().innerText(),/Zugehöriger Bon.*linked-prior/);
    await receipts.last().locator('summary').click();
    await receipts.last().locator('a').click();
    const otherShift=reviewer.locator(new URL(reviewer.url()).hash);
    await otherShift.locator('summary').click();
    await otherShift.getByText('Bons dieser Schicht auf Seite 1',{exact:true}).click();
    await reviewer.waitForURL(/bon_page=1#bon-/);
    assert.match(await reviewer.locator(new URL(reviewer.url()).hash).innerText(),/page-001/);
    await pages.getByText('Alle Bons anzeigen').click();
    await reviewer.waitForURL(/bon_page=all#kassenbons/);
    assert.equal(await receipts.count(),102);
    assert.equal(new Set(await receipts.evaluateAll(rows=>rows.map(r=>r.id))).size,102);
    console.log('PASS paged and complete receipts, linked prior year and return across pages');
    const profile=await reviewer.context().newPage();
    await profile.goto(url+'?view=portal&tab=changes');
    const csrf=await profile.locator('input[name=csrf]').first().inputValue({timeout:9000});
    await profile.close();
    assert.ok(csrf);
    const draft=new URL(await reviewer.locator('.treasury a[href*="treasury_file=draft"]').getAttribute('href'),portal).href;
    for(const decision of ['save','submit','record','return','check','approve','reopen','publish','hide']){
        const response=await reviewer.context().request.post(portal,{form:{csrf,action:'treasury-change',decision,version:'2',confirm:'1',examiner:'own-list-reader',note:'Test'},maxRedirects:0});
        assert.equal(response.status(),403,decision);
        assert.match(await response.text(),/Unzulässige Aktion/);
    }
    console.log('PASS nine portal writes denied with valid CSRF');
    assert.ok(await reviewer.locator('.treasury').evaluate(el=>el.scrollWidth<=el.clientWidth+1));
    await admin.goto(office);
    await admin.locator('.treasury [name=note]').fill('Schriftlicher Bericht');
    await decide(admin,'record');
    assert.equal((await reviewer.context().request.get(draft)).status(),403);
    await reviewer.reload();
    assert.equal(await reviewer.locator('[data-audit]').count(),0);
    assert.equal(await reviewer.locator('[data-review-journal]').count(),0);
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
