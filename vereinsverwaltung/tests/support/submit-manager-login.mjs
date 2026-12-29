import {waitForLoginLayout} from './login-layout.mjs';

// Keep one deadline and one real click. A parallel URL timeout can mask
// Playwright's click diagnostics when the no-script layout is still moving.
export async function submitManagerLogin(page, button, origin, role, timeout) {
  const deadline = performance.now() + timeout;
  const remaining = () => Math.max(1, deadline - performance.now());
  const responses = [];
  const observe = response => {
    const request = response.request();
    if (request.isNavigationRequest() && request.frame() === page.mainFrame())
      responses.push([request.method(), response.status()]);
  };
  let stage = 'layout';
  page.on('response', observe);
  try {
    await page.waitForLoadState('load', {timeout: remaining()});
    await waitForLoginLayout(button, Math.min(2000, remaining()));
    stage = 'click';
    await button.click({timeout: remaining()});
    stage = 'destination';
    await page.waitForURL(url => url.origin === origin && url.pathname === '/vereinsverwaltung/',
      {waitUntil: 'domcontentloaded', timeout: remaining()});
    if (responses.filter(([method]) => method === 'POST').length !== 1)
      throw new Error('Expected exactly one login POST');
  } catch (error) {
    console.error(JSON.stringify({role, stage, responses}));
    throw error;
  } finally {
    page.off('response', observe);
  }
}
