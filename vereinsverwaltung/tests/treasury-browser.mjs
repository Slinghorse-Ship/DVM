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
// Use actual sequential keyboard focus. A locator.press() could focus a control
// that cannot be reached by Tab, and an API GET would not exercise the link.
async function keyboardJournal(page,role,route,width){
    await page.setViewportSize({width,height:880});
    await page.goto(role==='office'?route.replace('year=2024','year=2023'):route);
    const view=page.locator('[data-review-journal]');
    const year=page.locator('.tr-top select[name=year]');
    const account=view.locator('select[name=account]');
    const press=key=>page.keyboard.press(key);
    async function reach(target,back=false){
        await target.waitFor({state:'attached'});
        for(let n=0;n<160;n++){
            if(await target.evaluate(el=>el===document.activeElement)){
                const focus=await target.evaluate(async el=>{
                    await new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(done)));
                    const r=el.getBoundingClientRect(),s=getComputedStyle(el);
                    return {visible:el.matches(':focus-visible'),outline:s.outlineStyle,size:parseFloat(s.outlineWidth),
                        clear:[.1,.5,.9].every(y=>el.contains(document.elementFromPoint(r.x+r.width/2,r.y+y*r.height))),
                        box:[r.x,r.y,r.right,r.bottom].map(Math.round)};
                });
                assert.ok(focus.visible&&focus.clear&&focus.size>0&&focus.outline!=='none',
                    role+' '+width+' '+target+' '+JSON.stringify(focus));
                return;
            }
            await press(back?'Shift+Tab':'Tab');
        }
        assert.fail(role+' '+width+' keyboard cannot reach '+target);
    }
    await reach(year);
    assert.equal(await year.inputValue(),role==='office'?'2023':'2024');
    await press(role==='office'?'ArrowUp':'Home');
    assert.equal(await year.inputValue(),'2024');
    await reach(page.locator('.tr-top button'));
    const oldYear=await year.elementHandle();
    const [response]=await Promise.all([page.waitForResponse(r=>r.request().method()==='GET'&&new URL(r.url()).searchParams.get('year')==='2024'),press('Enter')]);
    assert.equal(response.status(),200);
    await oldYear.waitForElementState('hidden');
    await page.waitForURL(u=>u.searchParams.get('year')==='2024');
    await reach(account);
    await press('Home');
    await press('g');
    const bank=await account.inputValue();
    assert.ok(bank);
    assert.match(await account.locator('option:checked').innerText(),/Girokonto.*95,00/);
    await reach(view.locator('[data-bank-journal-submit]'));
    await Promise.all([page.waitForURL(u=>u.searchParams.get('account')===bank),press('Enter')]);
    const snapshots=[];
    for(const mode of ['submitted','current']){
        if(mode==='current'){
            await reach(view.getByText('Aktuelle Umsätze',{exact:true}),true);
            await Promise.all([page.waitForURL(/journal=current/),press('Enter')]);
        }
        await page.locator('[data-review-journal="'+mode+'"]').waitFor();
        assert.equal(await account.inputValue(),bank);
        const rows=view.locator('[data-bank-journal-row]');
        const originals=view.locator('[data-review-original]');
        const count=mode==='submitted'?1:2;
        assert.equal(await rows.count(),count);
        assert.equal(await originals.count(),count);
        assert.match(await rows.last().innerText(),/20,00/);
        if(count===2)assert.match(await rows.first().innerText(),/7,25/);
        assert.match(await account.locator('option:checked').innerText(),count===1?/95,00/:/102,25/);
        if(role==='auditor')assert.equal(await page.locator('.treasury form[method=post],.treasury a[href*=quick_match]').count(),0);
        snapshots.push({summary:await view.innerText(),ids:await rows.evaluateAll(list=>list.map(el=>el.dataset.bankTransaction)),bank});
        const original=originals.filter({hasText:'Original · Version '+count});
        await reach(original);
        const [file]=await Promise.all([page.waitForEvent('download'),press('Enter')]);
        assert.equal(fs.readFileSync(await file.path(),'utf8'),'Version '+count);
        await reach(account,true);
        assert.equal(await account.inputValue(),bank);
        assert.equal(await view.innerText(),snapshots.at(-1).summary);
        if(role==='office'&&width===320){
            const receipt=rows.last().locator('.journal-row-action a').first();
            const detail=new URL(await receipt.getAttribute('href'),page.url());
            assert.equal(detail.searchParams.get('return_journal'),mode);
            assert.equal(detail.searchParams.get('jr_year'),'2024');
            assert.equal(detail.searchParams.get('jr_account'),bank);
            await Promise.all([page.waitForURL(u=>u.searchParams.get('tab')==='receipts'),receipt.press('Enter')]);
            const back=page.locator('[data-invoice-receipt-back]');
            await Promise.all([page.waitForURL(u=>u.hash==='#bank-journal'),back.press('Enter')]);
            assert.equal(await year.inputValue(),'2024');
            assert.equal(await account.inputValue(),bank);
            assert.equal(await view.getAttribute('data-review-journal'),mode);
            assert.equal(await view.innerText(),snapshots.at(-1).summary);
            console.log('PASS office receipt returns to filtered 2024 journal '+mode);
        }
    }
    if(width===320){
        // A page-level width check misses clipped text inside the report's scrolling wrapper.
        const cards=await view.evaluate(el=>{
            document.documentElement.style.fontSize='32px';
            const area=el.querySelector('.tr-scroll');
            const cells=[...area.querySelectorAll('[data-bank-journal-row] td')];
            for(const n of area.querySelectorAll('td,td *,[data-bank-journal-count]'))n.style.fontFamily='monospace';
            return {size:getComputedStyle(document.documentElement).fontSize,width:area.clientWidth,
                content:area.scrollWidth,overflow:cells.filter(n=>n.scrollWidth>n.clientWidth+1).length};
        });
        assert.equal(cards.size,'32px');
        assert.ok(cards.width>0&&cards.content<=cards.width+1&&cards.overflow===0,JSON.stringify(cards));
        console.log('PASS double text journal cards '+role);
    }
    console.log('PASS keyboard journal '+role+' '+width+' year 2024 submitted 95.00 current 102.25 original versions 1 and 2');
    return snapshots;
}
async function checkShiftReports(page){
    const shift=id=>page.locator('#shift-'+Buffer.from(id).toString('hex'));
    const open=async id=>{
        const panel=shift(id);
        await panel.locator(':scope > summary').press('Enter');
        assert.ok(await panel.evaluate(el=>el.open&&el.scrollWidth<=el.clientWidth+1));
        return panel;
    };
    const current=await open('year-shift');
    const body=await current.innerText();
    for(const detail of ['gezählt 3,00 €','Soll 3,00 € · Abweichung 0,00 €',
        'Zweckbetrieb · Sphäre 3 · SKR42 43000','Brutto 1,07 € · darin enthaltene Umsatzsteuer 0,07 €',
        'Wirtschaftlicher Geschäftsbetrieb · Sphäre 4 · SKR42 44000','Brutto 1,19 € · darin enthaltene Umsatzsteuer 0,19 €',
        'Beim Abschluss noch nicht zugeordnet: 0,74 €','Buchungs-ID: '+'a'.repeat(32),'Zahlungs-ID: '+'b'.repeat(32)])
        assert.ok(body.includes(detail),detail);
    assert.doesNotMatch(body,/groups|unassigned|Grund:/);
    assert.ok(!(await page.locator('[data-audit]').textContent()).includes('excluded-note'));
    const empty=await open('no-cash');
    assert.match(await empty.innerText(),/Keine Barzahlung übertragen/);
    const linked=await open('other-year');
    const text=await linked.innerText();
    assert.match(text,/Abschluss aus anderem Jahr.*2025-01-01.*gezählt 0,99 €/);
    assert.ok(text.includes('Soll 1,00 € · Abweichung -0,01 €')&&text.includes('Grund: Wechselgeld '+'X'.repeat(96)));
    assert.ok(text.includes('Beim Abschluss noch nicht zugeordnet: 1,00 €'));
    const id=text.match(/Zahlungs-ID: ([a-f0-9]{32})/)[1];
    const target='#payment-'+Buffer.from(id).toString('hex');
    assert.equal(await linked.locator('a').getAttribute('href'),target);
    await linked.locator('a').press('Enter');
    await page.waitForURL(u=>u.hash===target);
    assert.equal(await page.locator(target+' a[href="#'+await linked.getAttribute('id')+'"]').count(),1);
    await page.goBack();
    for(const [key,raw] of [['page-shift',[]],['old-format',{groups:{'<alt>':{gross:100,rate:'<b>Alt</b>'}},entries:[],unassigned:0,transfer:null}]]){
        const fallback=(await open(key)).locator('details');
        assert.ok(!await fallback.evaluate(el=>el.open));
        await fallback.locator('summary').focus();
        await page.keyboard.press('Space');
        await fallback.locator('code').waitFor();
        assert.deepEqual(JSON.parse(await fallback.locator('code').textContent()),raw);
        assert.equal(await fallback.locator('code *').count(),0);
        await fallback.locator('summary').press('Enter');
    }
    assert.equal(await page.locator('.treasury form[method=post]').count(),0);
    console.log('PASS shift breakdown, cents, payment links, keyboard and escaped legacy reports');
}
async function checkPanels(page){
    const view=page.locator('[data-review-journal]');
    const nav=page.locator('[data-receipt-pages]').first();
    const bank=view.locator('.bank-catalogue-pager');
    const account=view.locator('select[name=account]');
    const bankId=await account.locator('option').filter({hasText:'Own current bank coding'}).getAttribute('value');
    const navigate=async control=>{
        const old=page.url();
        await control.click();
        await page.waitForURL(u=>u.href!==old);
    };
    const filters={account:bankId,bank_q:'Vereinsfest & Café',bank_from:'2024-02-01',bank_to:'2024-02-29',
        bank_amount:'1,00',bank_direction:'income',assignment:'assigned'};
    const assertState=async(bankPage,receiptPage,mode='current')=>{
        assert.equal(await view.getAttribute('data-review-journal'),mode);
        assert.equal(await page.locator('.treasury form[method=post]').count(),0);
        for(const [key,value] of Object.entries(filters))
            assert.equal(await view.locator('[data-bank-journal-filter] [name='+key+']').inputValue(),value,key);
        assert.match(await bank.innerText(),new RegExp('Seite '+bankPage+' von 2 · 41 Treffer'));
        assert.equal(await view.locator('[data-bank-journal-row]').count(),bankPage===2?1:40);
        assert.equal(await page.locator('[data-audit] details[id^=bon-]').count(),receiptPage==='all'?102:receiptPage===1?100:2);
    };
    await navigate(view.getByText('Aktuelle Umsätze',{exact:true}));
    for(const [key,value] of Object.entries(filters)){
        const field=view.locator('[data-bank-journal-filter] [name='+key+']');
        if(['account','assignment','bank_direction'].includes(key))await field.selectOption(value);
        else await field.fill(value);
    }
    await navigate(view.locator('[data-bank-journal-submit]'));
    await assertState(1,1);
    await navigate(bank.locator('[rel=next]'));
    await assertState(2,1);
    await nav.getByText('Alle Bons anzeigen').focus();
    await page.keyboard.press('Shift+Tab');
    assert.ok(await nav.locator('[rel=next]').evaluate(el=>document.activeElement===el));
    await Promise.all([page.waitForURL(/bon_page=2#kassenbons/),page.keyboard.press('Enter')]);
    await assertState(2,2);
    await page.goBack();
    await page.waitForURL(u=>u.searchParams.get('bank_page')==='2'&&!u.searchParams.has('bon_page'));
    await assertState(2,1);
    await navigate(nav.locator('[rel=next]'));
    await navigate(bank.locator('[rel=prev]'));
    await assertState(1,2);
    await bank.locator('[name=bank_page]').selectOption('2');
    await navigate(bank.locator('button'));
    await assertState(2,2);
    await navigate(view.locator('[data-bank-journal-submit]'));
    await assertState(1,2);
    await navigate(view.getByText('Eingereichte Umsätze',{exact:true}));
    await assertState(1,2,'submitted');
    await navigate(view.getByText('Aktuelle Umsätze',{exact:true}));
    await navigate(bank.locator('[rel=next]'));
    const target=page.locator('[data-audit] details[id^=bon-]').last();
    await target.locator('summary').click();
    await target.locator('a').click();
    const shift=page.locator(new URL(page.url()).hash);
    await shift.locator(':scope > summary').click();
    await shift.getByText('Bons dieser Schicht auf Seite 1',{exact:true}).click();
    await page.waitForURL(/bon_page=1#bon-/);
    await assertState(2,1);
    await navigate(nav.getByText('Alle Bons anzeigen'));
    await assertState(2,'all');
    await navigate(bank.locator('[rel=prev]'));
    await assertState(1,'all');
    await navigate(view.getByText('Filter zurücksetzen',{exact:true}));
    assert.equal(await account.inputValue(),bankId);
    assert.equal(await view.locator('[data-bank-journal-filter] [name=bank_q]').inputValue(),'');
    assert.equal(await page.locator('[data-audit] details[id^=bon-]').count(),102);
    await page.goto(portal+'&journal=current&account=unavailable&bon_page=999&bank_page=999&proof=x&decision=x&other=x');
    const clean=new URL(await nav.locator('[rel=next]').getAttribute('href'),portal);
    assert.deepEqual([...clean.searchParams.keys()].sort(),['bon_page','journal','tab','treasury','view','year']);
    assert.equal(clean.searchParams.get('journal'),'current');
    assert.equal(await view.locator('[name=bon_page]').count(),0);
    console.log('PASS independent receipt and journal pages, mode, filters, keyboard, Back, shift and all receipts');
    await page.goto(portal);
}
async function compareJournal(){
    const results=[];
    for(const [role,route,client] of [['office',office,43],['auditor',portal,44]]){
        const page=await session(role,client);
        const view=page.locator('[data-review-journal]');
        const rows=view.locator('[data-bank-journal-row]');
        const account=view.locator('select[name=account]');
        const snapshots=[];
        for(const width of [320,1280])snapshots.push(await keyboardJournal(page,role,route,width));
        await page.setViewportSize({width:360,height:880});
        await page.goto(route+'&bon_page=2');
        assert.equal(await view.locator('[name=bon_page],a[href*="bon_page="]').count(),0);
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
        if(role==='office'){
            await page.locator('.tr-top select[name=year]').selectOption('2023');
            await page.locator('.tr-top button').click();
            await page.waitForURL(u=>u.searchParams.get('year')==='2023');
            assert.deepEqual([...new URL(page.url()).searchParams.keys()].sort(),['tab','treasury','view','year']);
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
    await checkShiftReports(reviewer);
    await reviewer.goto(portal);
    await checkPanels(reviewer);
    const bon=reviewer.locator('[data-audit] details[id^=bon-]').filter({hasText:'year-proof'});
    assert.match(await bon.locator('summary').innerText(),/2024-01-01 00:10:00 CET/);
    await bon.locator('summary').click();
    const shiftTarget=await bon.locator('a').getAttribute('href');
    assert.match(shiftTarget,/^#shift-[0-9a-f]+$/);
    await bon.locator('a').click();
    const closing=reviewer.locator(shiftTarget);
    assert.match(await closing.locator(':scope > summary').innerText(),/2024-01-01 00:30:00 CET/);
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
    await otherShift.locator(':scope > summary').click();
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
