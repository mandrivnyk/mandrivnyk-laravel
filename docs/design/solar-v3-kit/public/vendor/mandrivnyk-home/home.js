(() => {
  'use strict';
  const root = document.querySelector('.solar');
  if (!root) return;
  const toggle = root.querySelector('[data-menu-toggle]');
  const menu = root.querySelector('#main-nav');
  const closeMenu = () => { menu.classList.remove('is-open'); toggle.setAttribute('aria-expanded', 'false'); };
  toggle?.addEventListener('click', () => { const open = toggle.getAttribute('aria-expanded') !== 'true'; toggle.setAttribute('aria-expanded', String(open)); menu.classList.toggle('is-open', open); });
  document.addEventListener('keydown', e => { if(e.key === 'Escape' && menu?.classList.contains('is-open')) { closeMenu(); toggle.focus(); } });
  document.addEventListener('click', e => { if (!e.target.closest('.navigation') && menu) closeMenu(); });
  matchMedia('(min-width:601px)').addEventListener('change', e => { if(e.matches && menu) closeMenu(); });
  const form = root.querySelector('[data-dates]');
  if(form) {
    const start = form.elements.start_date, end = form.elements.end_date;
    const error = form.querySelector('[data-date-error]');
    const now = new Date();
    const today = `${now.getFullYear()}-${String(now.getMonth()+1).padStart(2,'0')}-${String(now.getDate()).padStart(2,'0')}`;
    start.min = today; end.min = today;
    const validate = () => {
      end.min = start.value || today;
      const invalid = start.value && end.value && end.value < start.value;
      const message = invalid ? 'Дата повернення не може бути раніше дати отримання.' : '';
      end.setCustomValidity(message);error.textContent = message;
      return !invalid;
    };
    start.addEventListener('change', validate);end.addEventListener('change', validate);
    form.addEventListener('submit', e => { if(!validate()) { e.preventDefault(); end.reportValidity(); } });
  }
  // Local preview favorites. Replace using the documented event hook for your account/cart API.
  const storageKey = 'mandrivnyk-home-demo-favorites';
  let saved = new Set();
  try { const raw = JSON.parse(localStorage.getItem(storageKey) || '[]'); if(Array.isArray(raw)) saved = new Set(raw.filter(x => typeof x === 'string')); } catch(_) {}
  let toastTimer;
  const notify = message => {const toast=root.querySelector('[data-toast]');toast.textContent=message;toast.classList.add('visible');clearTimeout(toastTimer);toastTimer=setTimeout(()=>toast.classList.remove('visible'),3500);};
  root.querySelectorAll('[data-save]').forEach(button => {
    const id = button.dataset.save;
    button.setAttribute('aria-pressed',String(saved.has(id)));
    button.addEventListener('click', () => {
      const event = new CustomEvent('mandrivnyk:favorite', {bubbles:true,cancelable:true,detail:{id,selected:!saved.has(id),button}});
      if(!button.dispatchEvent(event)) return;
      const selected = !saved.has(id);selected ? saved.add(id) : saved.delete(id);
      button.setAttribute('aria-pressed',String(selected));
      try {localStorage.setItem(storageKey, JSON.stringify([...saved]));notify(selected?'Збережено в цьому браузері':'Видалено зі збережених у цьому браузері');}
      catch(_) {notify('Змінено до перезавантаження сторінки');}
    });
  });
})();
