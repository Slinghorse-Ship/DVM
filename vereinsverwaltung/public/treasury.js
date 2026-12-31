(() => {
  function balance(field) {
    const out = field.nextElementSibling;
    const raw = field.value.trim();
    const valid = /^-?\d{1,10}([,.]\d{1,2})?$/.test(raw);
    const delta = Math.round(Number(raw.replace(',', '.')) * 100) - Number(field.dataset.balance);
    out.toggleAttribute('data-error', !!raw && (!valid || delta !== 0));
    out.textContent = !raw ? '' : !valid ? 'Bitte einen Betrag wie 125,50 eingeben.'
      : delta ? 'Differenz ' + (delta / 100).toLocaleString('de-DE', {style: 'currency', currency: 'EUR'}) : '✓ Stimmt überein';
  }
  function init() {
    document.querySelectorAll('.treasury [data-balance]').forEach(balance);
    const deck = document.querySelector('[data-slides]');
    if (!deck || deck.dataset.ready) return;
    deck.dataset.ready = '1';
    const sections = [...deck.querySelectorAll('[data-slide]')];
    const prev = deck.querySelector('[data-prev]');
    const next = deck.querySelector('[data-next]');
    const full = deck.querySelector('[data-full]');
    let pos = 0;
    function move(step) {
      pos = Math.min(sections.length - 1, Math.max(0, pos + step));
      sections.forEach((s, i) => { s.hidden = i !== pos; });
      prev.disabled = pos === 0;
      next.disabled = pos === sections.length - 1;
      deck.querySelector('output').textContent = (pos + 1) + ' / ' + sections.length;
      window.scrollTo(0, 0);
    }
    prev.onclick = () => move(-1);
    next.onclick = () => move(1);
    full.hidden = !document.fullscreenEnabled;
    full.onclick = () => document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen();
    document.addEventListener('keydown', e => {
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      // Keep native scrolling and focus even at the first and last column.
      const table = e.target.closest?.('.tr-scroll');
      if (table && table.scrollWidth > table.clientWidth) return;
      move(e.key === 'ArrowLeft' ? -1 : 1);
    });
    deck.querySelector('nav').hidden = false;
    move(0);
  }
  if (!window.dvmTreasuryLoaded) {
    document.addEventListener('input', e => { if (e.target.matches('.treasury [data-balance]')) balance(e.target); });
    window.dvmTreasuryLoaded = true;
  }
  init();
})();
