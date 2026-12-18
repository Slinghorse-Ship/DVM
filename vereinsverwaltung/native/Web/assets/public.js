(() => {
  'use strict';
  const menu = document.querySelector('.site-header .site-menu-toggle');
  const nav = document.getElementById('nav');
  if (menu && nav) document.documentElement.classList.add('site-menu-ready');
  const setExpanded = (expanded) => {
    menu?.setAttribute('aria-expanded', String(expanded));
    nav?.classList.toggle('open', expanded);
  };
  menu?.addEventListener('click', () => {
    const expanded = menu.getAttribute('aria-expanded') !== 'true';
    setExpanded(expanded);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && menu?.getAttribute('aria-expanded') === 'true') {
      setExpanded(false);
      menu.focus();
    }
  });
  const mobile = window.matchMedia('(max-width: 600px)');
  mobile.addEventListener('change', (event) => {
    if (!event.matches) setExpanded(false);
  });
})();

(() => {
  'use strict';
  document.querySelectorAll('.kh-share').forEach(panel => {
    const button = panel.querySelector('[data-copy-event]');
    const input = panel.querySelector('input[readonly]');
    const status = panel.querySelector('[role=status]');
    if (!button || !input || !status) return;
    button.hidden = false;
    input.hidden = true;
    button.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(input.value);
        status.textContent = 'Link kopiert.';
        input.hidden = true;
      } catch {
        input.hidden = false;
        input.focus();
        input.select();
        status.textContent = 'Bitte den markierten Link kopieren.';
      }
    });
    panel.addEventListener('toggle', () => {
      if (!panel.open) {
        input.hidden = true;
        status.textContent = '';
      }
    });
  });
})();
