'use strict';
const cart = new Map();
const euro = cents => (cents / 100).toLocaleString('de-DE', {style: 'currency', currency: 'EUR'});
function renderCart() {
  const container = document.querySelector('#pos-cart');
  if (!container) return;
  container.replaceChildren(); let total = 0;
  for (const [id, line] of cart) {
    const row = document.createElement('div'); row.className = 'pos-cart-row';
    const label = document.createElement('span'); label.textContent = `${line.quantity} × ${line.label}`;
    const amount = document.createElement('strong'); amount.textContent = euro(line.quantity * line.price); total += line.quantity * line.price;
    const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '−'; remove.setAttribute('aria-label', `Ein ${line.label} entfernen`);
    remove.addEventListener('click', () => {if (--line.quantity === 0) cart.delete(id); renderCart();});
    row.append(label, amount, remove); container.append(row);
  }
  const sum = document.createElement('p'); sum.textContent = `Summe ${euro(total)}`; container.append(sum);
  document.querySelector('#pos-lines').value = JSON.stringify([...cart].map(([id, line]) => ({id, quantity: line.quantity})));
  document.querySelector('#pos-save-cart').disabled = cart.size === 0;
}
document.querySelectorAll('[data-product]').forEach(button => {button.addEventListener('click', () => {
  const id = button.dataset.product;
  const line = cart.get(id) || {label: button.dataset.label, price: Number(button.dataset.price), quantity: 0};
  if (line.quantity < 100) {line.quantity++; cart.set(id, line); renderCart();}
});button.disabled=false;});
document.querySelector('[data-print]')?.addEventListener('click', () => window.print());
document.querySelectorAll('[data-pos-received]').forEach(input => {
  const output = input.form.querySelector('[data-pos-change]');
  const update = () => {
    const raw = input.value.trim().replace(',', '.');
    const cents = /^\d+(?:\.\d{1,2})?$/.test(raw) ? Math.round(Number(raw) * 100) : NaN;
    const total = Number(input.dataset.posTotal);
    output.textContent = Number.isFinite(cents) ? (cents >= total ? `Rückgeld: ${euro(cents - total)}` : `Noch offen: ${euro(total - cents)}`) : 'Bitte den erhaltenen Betrag eingeben.';
  };
  input.addEventListener('input', update);update();
});
document.querySelectorAll('[data-native-payment]').forEach(button => button.addEventListener('click', async () => {
  if(window.DVMNative?.platform==='android' && button.dataset.nativeMethod==='sumup-tap'){document.querySelector('[data-native-notice]').textContent='Tap to Pay ist auf diesem Gerät nicht verfügbar. Kartenleser oder anderen Zahlungsweg wählen.';return;}
  if(window.DVMNative?.payments && typeof window.DVMNative.pay==='function'){
    button.disabled=true;try{const accepted=await window.DVMNative.pay({attempt:button.dataset.nativePayment,csrf:button.dataset.csrf});if(!accepted)document.querySelector('[data-native-notice]').textContent='Zahlungsversuch nicht gestartet. Gespeicherten Stand prüfen.';}catch{document.querySelector('[data-native-notice]').textContent='Zahlungsversuch nicht bestätigt. Gespeicherten Stand prüfen.';}finally{button.disabled=false;}return;
  }
  const handler = window.webkit?.messageHandlers?.kulturhusPayment;
  if (!handler) {document.querySelector('[data-native-notice]').textContent = 'Kartenzahlung am Gerät nicht eingerichtet. Anderen Zahlungsweg wählen.'; return;}
  button.disabled = true;
  handler.postMessage({attempt: button.dataset.nativePayment, csrf: button.dataset.csrf});
}));
document.querySelectorAll('[data-pos-open]').forEach(link => link.addEventListener('click', () => {
  const panel = document.querySelector(link.hash);
  if (panel) panel.open = true;
}));
document.querySelectorAll('[data-pos-count]').forEach(input => {
  const form = input.form;
  input.addEventListener('input', () => {
    const raw = input.value.trim().replace(',', '.');
    const delta = Math.round(Number(raw) * 100) - Number(form.elements.expected.value);
    const valid = /^\d+(?:\.\d{1,2})?$/.test(raw);
    form.querySelector('[data-count-result]').textContent = !valid ? 'Bitte den gezählten Betrag eingeben.' :
      delta === 0 ? 'Der Bestand stimmt.' : (delta > 0 ? 'Mehr als erwartet: ' : 'Es fehlen: ') + euro(Math.abs(delta));
    form.elements.difference_confirm.checked = false;
    form.querySelector('[data-difference]').open = valid && delta !== 0;
  });
});
document.querySelectorAll('[data-desk-settings]').forEach(form => {
  const update = () => form.querySelectorAll('[data-modes]').forEach(node => {
    node.hidden = !node.dataset.modes.split(' ').includes(form.elements.mode.value);
  });
  form.addEventListener('change', update);
  update();
});
function posCents(value) {
  const input = value.trim().replace(',', '.');
  return /^\d{1,10}(?:\.\d{1,2})?$/.test(input) ? Math.round(Number(input) * 100) : NaN;
}
document.querySelectorAll('[data-desk-count]').forEach(form => {
  const update = () => {
    const cents = key => posCents(form.elements.namedItem(key).value);
    const received = cents('counted') - cents('opening') - cents('deposit') + cents('expenses') + cents('withdrawal');
    const result = form.querySelector('[data-count-summary]');
    result.textContent = Number.isFinite(received) ? 'Einnahmen laut Zählung ' + euro(received) : 'Bitte alle Beträge eintragen.';
    if (form.dataset.cash && Number.isFinite(received)) {
      result.textContent += ' · Differenz ' + euro(received - Number(form.dataset.cash));
    }
  };
  form.addEventListener('input', event => {
    if (event.target.type === 'text') {
      form.elements.confirm.checked = false;
      if (form.elements.variance) form.elements.variance.checked = false;
    }
    update();
  });
  update();
});
document.querySelectorAll('[data-practice]').forEach(panel => {
  const given = panel.querySelector('[data-demo-given]');
  const out = panel.querySelector('[data-demo-out]');
  panel.addEventListener('input', () => { out.textContent = ''; });
  panel.addEventListener('click', event => {
    if (event.target.matches('[data-product], .pos-cart-row button')) out.textContent = '';
  });
  panel.querySelector('#pos-save-cart').addEventListener('click', () => {
    const due = [...cart.values()].reduce((sum, item) => sum + item.price * item.quantity, 0);
    const delta = posCents(given.value) - due;
    out.textContent = !Number.isFinite(delta) ? 'Gegebenen Betrag eintragen.' :
      'Übung · ' + (delta < 0 ? 'Es fehlen ' : 'Rückgeld ') + euro(Math.abs(delta));
  });
  panel.querySelector('[data-demo-reset]').addEventListener('click', () => {
    cart.clear(); renderCart(); given.value = ''; out.textContent = '';
  });
});
