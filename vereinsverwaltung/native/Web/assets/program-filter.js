(() => {
  'use strict';
  let main = document.querySelector('main[data-kh-program]');
  if (!main || !window.fetch || !window.AbortController || !window.history.pushState) return;
  const form = () => main.querySelector('form.program-filters');
  const status = () => main.querySelector('[data-program-status]');
  if (!form() || !status()) return;
  let timer, controller, composing = false, typed = false;
  let lastCount = status().textContent;
  let shown = location.pathname + location.search;
  function cancel() {
    clearTimeout(timer);
    controller?.abort();
    controller = null;
    main.removeAttribute('aria-busy');
    status().textContent = lastCount;
  }
  function filters() {
    const url = new URL(form().action);
    const data = new FormData(form());
    data.set('q',data.get('q').trim());
    url.search = new URLSearchParams(data);
    return url;
  }
  async function update(url,kind) {
    cancel();
    if (url.pathname + url.search === shown && kind !== 'back' && kind !== 'tab' && kind !== 'page') {
      if (kind !== 'typing') typed = false;
      return;
    }
    const job = new AbortController();
    controller = job;
    main.setAttribute('aria-busy','true');
    const info = setTimeout(() => {
      if (controller === job) status().textContent = 'Termine werden geladen …';
    },350);
    const timeout = setTimeout(() => job.abort(),18000);
    try {
      const response = await fetch(url,{signal:job.signal,credentials:'same-origin',mode:'same-origin',cache:'no-cache'});
      if (!response.ok || !response.headers.get('content-type')?.includes('text/html')) throw Error();
      const html = await response.text();
      if (controller !== job) return;
      const template = document.createElement('template');
      template.innerHTML = html;
      const incoming = template.content.querySelector('main[data-kh-program]');
      const nextForm = incoming?.querySelector('form.program-filters');
      if (!nextForm || !incoming.querySelector('[data-program-status]') || !incoming.querySelector('.event-list')) throw Error();
      const dest = new URL(response.url);
      if (kind !== 'back' && dest.href !== location.href) {
        history[typed && (kind === 'typing' || kind === 'submit') ? 'replaceState' : 'pushState'](null,'',dest);
      }
      typed = kind === 'typing';
      shown = dest.pathname + dest.search;
      const active = document.activeElement;
      const sameForm = form().contains(active) && ['typing','filter','submit'].includes(kind);
      const old = form();
      if (sameForm) {
        // Keep the real form, focus, selection and mobile keyboard while editing.
        const existing = old.closest('section');
        const next = nextForm.closest('section');
        const heading = incoming.querySelector('header');
        if (heading) main.querySelector('header').replaceWith(heading);
        if (incoming.dataset.urlContext) main.dataset.urlContext = incoming.dataset.urlContext;
        existing.querySelector('nav').replaceWith(next.querySelector('nav'));
        old.action = nextForm.action;
        while (old.nextSibling) old.nextSibling.remove();
        while (nextForm.nextSibling) existing.append(nextForm.nextSibling);
      } else {
        main.replaceWith(incoming);
        main = incoming;
      }
      for (const selector of ['title','link[rel=canonical]','meta[name=description]','meta[name=robots]','meta[property="og:title"]','meta[property="og:url"]','meta[property="og:description"]']) {
        const node = template.content.querySelector(selector);
        if (node) document.head.querySelector(selector)?.replaceWith(node);
      }
      lastCount = status().textContent;
      if (kind === 'page' || kind === 'tab') {
        const target = kind === 'page' ? status() : main.querySelector('h1');
        target.tabIndex = -1;
        target.focus({preventScroll:true});
        const header = document.querySelector('.site-header');
        const offset = header && getComputedStyle(header).position === 'sticky' ? header.offsetHeight : 0;
        window.scrollBy(0,target.getBoundingClientRect().top-offset-18);
      }
    } catch {
      if (controller !== job) return;
      status().textContent = 'Termine konnten nicht geladen werden. ';
      const retry = document.createElement('a');
      retry.href = url.href;
      retry.textContent = 'Seite direkt öffnen';
      status().append(retry);
    } finally {
      clearTimeout(info);
      clearTimeout(timeout);
      if (controller === job) { controller = null; main.removeAttribute('aria-busy'); }
    }
  }
  function schedule() {
    cancel();
    if (!composing) timer = setTimeout(() => update(filters(),'typing'),400);
  }
  document.addEventListener('compositionstart',e=>{ if (e.target===form().elements.q) { composing = true; cancel(); } });
  document.addEventListener('compositionend',e=>{ if (e.target===form().elements.q) { composing = false; schedule(); } });
  document.addEventListener('input',e=>{ if (e.target===form().elements.q) schedule(); });
  document.addEventListener('change',e=>{
    if (e.target.form===form() && e.target.matches('select')) update(filters(),'filter');
  });
  document.addEventListener('submit',e=>{
    if (e.target!==form()) return;
    e.preventDefault();
    update(filters(),'submit');
  });
  document.addEventListener('click',e=>{
    const a=e.target.closest('nav.program-filters a[href]');
    if (!a || !main.contains(a) || e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.altKey || e.shiftKey || a.origin!==location.origin) return;
    e.preventDefault();
    update(new URL(a.href),a.closest('[data-program-pages]') ? 'page' : 'tab');
  });
  window.addEventListener('popstate',()=>update(new URL(location.href),'back'));
  window.addEventListener('pagehide',cancel);
})();