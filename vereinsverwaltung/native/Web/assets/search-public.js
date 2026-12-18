(() => {
  'use strict';
  const main = document.querySelector('[data-public-search]');
  if (!main || !window.fetch || !window.AbortController || !window.history.pushState) return;
  const form = main.querySelector('form[role=search]'), field = form.elements.q;
  const notice = main.querySelector('[data-search-notice]');
  let block = main.querySelector('[data-search-results]');
  let timer, pending, composing = false, rendered = location.href, typing = false;
  function target() {
    const url = new URL(form.action);
    url.search = new URLSearchParams(new FormData(form));
    if (field.value.trim()) url.searchParams.set('q',field.value.trim());
    else url.searchParams.delete('q');
    return url;
  }
  function stop() {
    clearTimeout(timer);
    pending?.abort();
    pending = null;
    block.removeAttribute('aria-busy');
    notice.hidden = true;
    notice.classList.remove('kh-sr');
  }
  async function load(url, mode) {
    stop();
    if (rendered === url.href) {
      if (mode === 'submit') typing = false;
      return;
    }
    const controller = new AbortController();
    pending = controller;
    block.setAttribute('aria-busy','true');
    const info = setTimeout(() => {
      if (pending === controller) {notice.textContent = 'Suche läuft …'; notice.hidden = false;}
    },450);
    const timeout = setTimeout(() => controller.abort(),15000);
    try {
      const r = await fetch(url,{headers:{'X-Kulturhus-Results':'1'},signal:controller.signal,cache:'no-store',redirect:'error'});
      if (!r.ok) throw Error();
      const html = await r.text();
      if (pending !== controller) return;
      const template = document.createElement('template');
      template.innerHTML = html;
      const results = template.content.querySelector('[data-search-results]');
      if (!results) throw Error();
      if (mode !== 'history' && url.href !== location.href) {
        history[typing && mode !== 'page' ? 'replaceState' : 'pushState'](null,'',url);
      }
      typing = mode === 'type';
      rendered = url.href;
      block.replaceWith(results);
      block = results;
      notice.textContent = block.querySelector('.kh-count')?.textContent || 'Direkt zu';
      notice.classList.add('kh-sr');
      notice.hidden = false;
      if (mode === 'page') {
        block.focus({preventScroll:true});
        block.scrollIntoView({block:'start'});
      }
    } catch {
      if (pending !== controller) return;
      notice.textContent = 'Die Suche ist gerade nicht erreichbar. Bitte versuche es erneut.';
      notice.hidden = false;
    } finally {
      clearTimeout(info);
      clearTimeout(timeout);
      if (pending === controller) { pending = null; block.removeAttribute('aria-busy'); }
    }
  }
  function schedule() {
    stop();
    if (!composing) timer = setTimeout(() => load(target(),'type'),field.value.trim() ? 400 : 0);
  }
  field.addEventListener('compositionstart',()=>{ composing = true; stop(); });
  field.addEventListener('compositionend',()=>{ composing = false; schedule(); });
  field.addEventListener('input',schedule);
  form.addEventListener('submit',e=>{ e.preventDefault(); load(target(),'submit'); });
  main.addEventListener('click',e=>{
    const a=e.target.closest('[data-search-pagination] a');
    if (!a || e.button || e.ctrlKey || e.metaKey || e.altKey || e.shiftKey || a.origin !== location.origin) return;
    e.preventDefault();
    field.value=new URL(a.href).searchParams.get('q') || '';
    load(new URL(a.href),'page');
  });
  window.addEventListener('popstate',()=>{
    typing=false;
    const url=new URL(location.href);
    field.value=url.searchParams.get('q') || '';
    load(url,'history');
  });
})();