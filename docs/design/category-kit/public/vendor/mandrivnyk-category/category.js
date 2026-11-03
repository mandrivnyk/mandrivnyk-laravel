(() => {
 'use strict';
 const root=document.querySelector('.ct'); if(!root) return;
 root.classList.add('sn-js');
 let timer;
 const notify=message=>{const toast=root.querySelector('.ct-toast');toast.textContent=message;toast.hidden=false;clearTimeout(timer);timer=setTimeout(()=>{toast.hidden=true;},5000);};
 const menu=root.querySelector('#nav-links'), toggle=root.querySelector('[data-menu-toggle]');
 toggle?.addEventListener('click',()=>{const open=toggle.getAttribute('aria-expanded')!=='true';toggle.setAttribute('aria-expanded',String(open));menu.classList.toggle('is-open',open);});
 root.addEventListener('keydown',e=>{if(e.key==='Escape' && menu?.classList.contains('is-open')){menu.classList.remove('is-open');toggle.setAttribute('aria-expanded','false');toggle.focus();}});
 // Initial mobile state only. Resizing does not overwrite a user's disclosure choices.
 if(window.matchMedia('(max-width:767px)').matches){root.querySelector('.ct-catalog').open=false;root.querySelector('.ct-filter').open=false;}
 const expand=root.querySelector('[data-expand-table]');
 expand.addEventListener('click',()=>{const open=expand.getAttribute('aria-expanded')!=='true';expand.setAttribute('aria-expanded',String(open));root.querySelector('#price-table').classList.toggle('is-expanded',open);expand.textContent=open?'Згорнути таблицю':'Розкрити таблицю';});
 const form=root.querySelector('[data-filter-form]');
 const min=form.elements.weight_min,max=form.elements.weight_max,error=form.querySelector('[data-filter-error]');
 function validate(){max.setCustomValidity('');error.textContent='';if(min.value!=='' && max.value!=='' && Number(min.value)>Number(max.value)){error.textContent='Мінімальна вага не може перевищувати максимальну.';max.setCustomValidity(error.textContent);}}
 min.addEventListener('input',validate);max.addEventListener('input',validate);
 form.addEventListener('submit',e=>{validate();if(!form.checkValidity()){e.preventDefault();form.reportValidity();}});
 const preview=root.hasAttribute('data-preview');
 const initialCounts={favorites:Number(root.querySelector('[data-favorite-count]').textContent),compare:Number(root.querySelector('[data-compare-count]').textContent)};
 const chosen={favorites:new Set(),compare:new Set()};
 root.querySelectorAll('[data-toggle]').forEach(button=>button.addEventListener('click',()=>{
  const action=button.dataset.toggle,id=button.dataset.productId;
  if(preview){const set=chosen[action];set.has(id)?set.delete(id):set.add(id);button.setAttribute('aria-pressed',String(set.has(id)));root.querySelector(action==='favorites'?'[data-favorite-count]':'[data-compare-count]').textContent=initialCounts[action]+set.size;notify('Демонстрація: зміна діє лише до перезавантаження.');return;}
  // Integration adapter must preventDefault(), call its API, then update state on SUCCESS.
  const event=new CustomEvent('mandrivnyk:product-action',{bubbles:true,cancelable:true,detail:{action,productId:id,button}});
  if(button.dispatchEvent(event)) notify('Цю дію ще не підключено до сервера.');
 }));
 if(preview){
  root.addEventListener('click',e=>{const a=e.target.closest('a');if(!a) return;
   if(a.hasAttribute('data-reset-filters')){e.preventDefault();form.reset();validate();notify('Демонстраційні фільтри скинуто.');return;}
   if(a.getAttribute('href')?.startsWith('/')){e.preventDefault();notify('Маршрут у проєкті: '+a.getAttribute('href'));}
  });
  root.querySelectorAll('form').forEach(f=>f.addEventListener('submit',e=>{e.preventDefault();if(f.checkValidity())notify('GET '+f.getAttribute('action')+'?'+new URLSearchParams(new FormData(f)).toString());}));
 }
})();
