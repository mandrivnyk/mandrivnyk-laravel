/* UI only. Server must validate every submitted ID, quantity, availability and price. */
(() => {
  'use strict';
  const root = document.querySelector('[data-cart]');
  if (!root) return;
  const form = root.querySelector('[data-cart-form]');
  const all = root.querySelector('[data-select-all]');
  const money = value => new Intl.NumberFormat('uk-UA', { maximumFractionDigits: 2 }).format(value / 100) + ' грн';
  const rows = () => [...root.querySelectorAll('[data-item]')];
  const text = (selector, value) => root.querySelectorAll(selector).forEach(el => { el.textContent = value; });
  function normalize(input) {
    const min = Number(input.min), max = Number(input.max);
    input.value = String(Math.max(min, Math.min(max, Math.trunc(Number(input.value)) || min)));
    return Number(input.value);
  }
  function update() {
    const sums = { rental: 0, purchase: 0 };
    let selected = 0, cash = 0, documentDeposit = 0;
    rows().forEach(row => {
      const input = row.querySelector('[data-quantity]');
      const qty = normalize(input), amount = qty * Number(row.dataset.price);
      row.querySelector('[data-line-total]').textContent = money(amount);
      row.querySelector('[data-step="-1"]').disabled = qty <= Number(input.min);
      row.querySelector('[data-step="1"]').disabled = qty >= Number(input.max);
      if (row.querySelector('[data-select]').checked) {
        selected++;
        sums[row.dataset.type] += amount;
        if (row.dataset.type === 'rental') {
          cash += qty * Number(row.dataset.depositCash);
          documentDeposit += qty * Number(row.dataset.depositDocument);
        }
      }
    });
    root.querySelectorAll('[data-section]').forEach(section => {
      const sectionRows = [...section.querySelectorAll('[data-item]')];
      const selectedRows = sectionRows.filter(row => row.querySelector('[data-select]').checked);
      section.querySelector('[data-section-count]').textContent = sectionRows.length;
      section.querySelector('[data-section-empty]').hidden = sectionRows.length > 0;
      section.querySelector('[data-subtotal]').textContent = money(sums[section.dataset.section]);
      section.querySelector('[data-unselected]').hidden = selectedRows.length > 0 || sectionRows.length === 0;
    });
    all.checked = rows().length > 0 && selected === rows().length;
    all.indeterminate = selected > 0 && selected < rows().length;
    all.disabled = rows().length === 0;
    text('[data-count]', rows().length);
    text('[data-selected-count]', selected);
    text('[data-total]', money(sums.rental + sums.purchase));
    text('[data-deposit-cash]', money(cash));
    text('[data-deposit-document]', money(documentDeposit));
    root.querySelector('[data-deposit]').hidden = !rows().some(row => row.dataset.type === 'rental' && row.querySelector('[data-select]').checked);
    const submit = root.querySelector('[data-submit]');
    submit.disabled = selected === 0 || submit.dataset.ready !== '1';
  }
  all.addEventListener('change', () => {
    rows().forEach(row => { row.querySelector('[data-select]').checked = all.checked; });
    update();
  });
  root.addEventListener('change', event => {
    if (event.target.matches('[data-select], [data-quantity]')) update();
  });
  root.addEventListener('click', event => {
    const button = event.target.closest('[data-step], [data-remove]');
    if (!button) return;
    const row = button.closest('[data-item]');
    if (button.hasAttribute('data-step')) {
      const input = row.querySelector('[data-quantity]');
      input.value = Number(input.value) + Number(button.dataset.step);
    } else {
      // Kept as a hidden field for the integrating controller. No server deletion is performed here.
      const removed = document.createElement('input');
      removed.type = 'hidden'; removed.name = 'removed[]'; removed.value = row.dataset.id;
      form.appendChild(removed);
      row.remove();
      root.querySelector('[data-status]').textContent = 'Позицію прибрано з поточного кошика.';
      all.focus();
    }
    update();
  });
  form.addEventListener('submit', event => {
    update();
    if (root.querySelector('[data-submit]').disabled) event.preventDefault();
  });
  update();
})();
