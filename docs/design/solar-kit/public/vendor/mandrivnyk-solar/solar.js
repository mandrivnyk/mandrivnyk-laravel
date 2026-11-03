(() => {
 'use strict';
 const root = document.querySelector('.sn');
 if (!root) return;
 root.classList.add('sn-js');
 const toggle = root.querySelector('[data-menu-toggle]');
 const menu = root.querySelector('#nav-links');
 function closeMenu() { menu.classList.remove('is-open'); toggle.setAttribute('aria-expanded','false'); }
 toggle.addEventListener('click', () => {
   const open = toggle.getAttribute('aria-expanded') !== 'true';
   toggle.setAttribute('aria-expanded', String(open)); menu.classList.toggle('is-open',open);
 });
 root.addEventListener('keydown', event => {
   if(event.key === 'Escape' && menu.classList.contains('is-open')) { closeMenu(); toggle.focus(); }
 });
 const form = root.querySelector('[data-dates]');
 const start = form.elements.start_date, end = form.elements.end_date;
 const error = form.querySelector('[data-date-error]');
 const now = new Date();
 const today = [now.getFullYear(),String(now.getMonth()+1).padStart(2,'0'),String(now.getDate()).padStart(2,'0')].join('-');
 start.min = today; end.min = today;
 function validateDates() {
   start.setCustomValidity(''); end.setCustomValidity(''); error.textContent = '';
   end.min = start.value || today;
   if(start.value && start.value < today) start.setCustomValidity('Оберіть сьогоднішню або майбутню дату.');
   if(start.value && end.value && end.value < start.value) {
     error.textContent = 'Дата повернення не може бути раніше дати отримання.';
     end.setCustomValidity(error.textContent);
   }
 }
 [start,end].forEach(el => el.addEventListener('change',validateDates));
 form.addEventListener('submit', event => {
   validateDates();
   if(!form.checkValidity()) { event.preventDefault(); form.reportValidity(); }
 });
 // Standalone preview intercepts project routes only; production Blade has no data-preview attribute.
 if(root.hasAttribute('data-preview')) {
   let timer;
   const notify = message => {
     let note = root.querySelector('.sn-preview-note');
     if(!note) { note = document.createElement('div'); note.className='sn-preview-note'; note.setAttribute('role','status'); root.appendChild(note); }
     note.textContent=message; note.hidden=false; clearTimeout(timer); timer=setTimeout(()=>{note.hidden=true;},5000);
   };
   root.addEventListener('click',event=>{
     const link=event.target.closest('a');
     if(link && link.getAttribute('href')?.startsWith('/')) { event.preventDefault(); notify('У проєкті відкриється: '+link.getAttribute('href')); }
   });
   root.querySelectorAll('form').forEach(el=>el.addEventListener('submit',event=>{
     event.preventDefault();
     if(el.checkValidity()) notify('У проєкті: '+el.getAttribute('action')+'?'+new URLSearchParams(new FormData(el)).toString());
   }));
 }
})();
