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
