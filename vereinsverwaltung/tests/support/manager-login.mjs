// Wait in Playwright's isolated world. With scripts disabled, a page-side
// polling function may stop during the login redirect even after it succeeds.
export async function waitForManagerPage(page, timeout) {
  await page.waitForURL(url => !/^\/login\/?$/.test(url.pathname), { waitUntil: 'load', timeout });
  await page.locator('main').first().waitFor({ state: 'attached', timeout });
  await page.locator('form [name="operation"][value="login"]').first().waitFor({ state: 'detached', timeout });
}

// Read-only browser profiles select a language once before opening the target.
// Keep all other manager submissions visible to the individual test guards.
export function singleLanguageChange(origin, locale) {
  let selected = false;
  return request => {
    const url = new URL(request.url());
    if (selected || request.method() !== 'POST' || url.origin !== origin ||
        url.pathname !== '/vereinsverwaltung/' || url.searchParams.get('view') !== 'settings' ||
        url.searchParams.get('tab') !== 'account' || url.searchParams.get('account_native') !== '1') return false;
    const form = new URLSearchParams(request.postData() || '');
    if (form.get('action') !== 'account-native' || form.get('operation') !== 'select-language' ||
        form.get('interface_locale') !== locale) return false;
    selected = true;
    return true;
  };
}

// Count every manager POST except the one verified language choice per
// profile. Retries or additional submissions must still reach the guard.
export async function loginBalanceProfile(c,origin,locale,email,password,check,errors,onPost) {
  const languageChange=singleLanguageChange(origin,locale);
  let selecting=false,changes=0;
  c.on('request',r=>{
    if(r.method()!=='POST'||!new URL(r.url()).pathname.startsWith('/vereinsverwaltung/'))return;
    if(selecting&&languageChange(r))changes++;
    else onPost();
  });
  const p=await c.newPage();
  p.setDefaultTimeout(60000);
  p.on('pageerror',e=>errors.push(e.message));
  check((await p.goto(origin+'/login',{waitUntil:'load'})).status()===200,'actual correction login opens');
  await p.locator('[name=email]').fill(email);
  await p.locator('[name=password]').fill(password);
  const [landing]=await Promise.all([
    p.waitForNavigation({waitUntil:'load'}),
    p.getByRole('button',{name:/^(Anmelden und Vereinsmanager öffnen|Sign in and open club manager)$/}).click()
  ]);
  await waitForManagerPage(p);
  check(landing?.status()===200&&new URL(p.url()).pathname==='/vereinsverwaltung/','login reaches the manager');
  await p.goto(origin+'/account?section=language',{waitUntil:'load'});
  const form=p.locator('form:has([name=operation][value=select-language])');
  await form.locator('[name=interface_locale]').selectOption(locale);
  selecting=true;
  const [selected]=await Promise.all([p.waitForNavigation({waitUntil:'load'}),form.getByRole('button').click()]);
  selecting=false;
  check(changes===1&&selected?.status()===200,'exactly one successful language selection');
  check((await p.locator('html').getAttribute('lang'))?.startsWith(locale),'selected interface language');
  return {c,p};
}
