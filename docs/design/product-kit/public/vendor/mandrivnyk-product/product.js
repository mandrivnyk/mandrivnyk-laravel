(function () {
'use strict';
function quote(start,end,quantity,rates,extra,weekend){
 const parse=s=>{if(!/^\d{4}-\d{2}-\d{2}$/.test(s))return NaN;const t=Date.parse(s+'T00:00:00Z');return Number.isFinite(t)&&new Date(t).toISOString().slice(0,10)===s?t:NaN;};
 const from=parse(start),to=parse(end);let days=(to-from)/86400000;
 if(!Number.isInteger(days)||days<1)throw Error('Повернення має бути пізніше за отримання.');
 if(!Number.isInteger(quantity)||quantity<1||quantity>99)throw Error('Оберіть цілу кількість від 1 до 99.');
 if(weekend&&days===3&&new Date(from).getUTCDay()===5&&new Date(to).getUTCDay()===1)days=2;
 const unit=days<=rates.length?rates[days-1]:rates[rates.length-1]+(days-rates.length)*extra;
 return {days,unit,total:unit*quantity};
}
if(typeof module!=='undefined'&&module.exports)module.exports={quote};
if(typeof document==='undefined')return;
document.body.classList.add('sn-js');
const $=s=>document.querySelector(s), all=s=>[...document.querySelectorAll(s)], money=n=>new Intl.NumberFormat('uk-UA').format(n)+' грн';
const toast=t=>{const e=$('.ct-toast');e.textContent=t;e.hidden=false;clearTimeout(toast.timer);toast.timer=setTimeout(()=>e.hidden=true,5000);};
const menu=$('[data-menu-toggle]');menu?.addEventListener('click',()=>{const open=menu.getAttribute('aria-expanded')!=='true';menu.setAttribute('aria-expanded',String(open));$('#nav-links').classList.toggle('is-open',open);});
if(matchMedia('(max-width:760px)').matches){$('.ct-catalog').open=false;$('.pd-rates').open=false;}
const main=$('#pd-main-image');all('[data-photo]').forEach((b,i)=>{b.setAttribute('aria-pressed',String(i===0));b.addEventListener('click',()=>{main.src=b.dataset.photo;main.alt=b.dataset.alt;all('[data-photo]').forEach(x=>x.setAttribute('aria-pressed',String(x===b)));});});
const dialog=$('#pd-zoom');$('[data-zoom]').addEventListener('click',()=>{dialog.querySelector('img').src=main.src;dialog.querySelector('img').alt=main.alt;dialog.showModal();});$('[data-close-zoom]').addEventListener('click',()=>dialog.close());dialog.addEventListener('click',e=>{if(e.target===dialog)dialog.close();});
const tabs=all('[role=tab]');function activate(tab){tabs.forEach(t=>{const yes=t===tab;t.setAttribute('aria-selected',String(yes));t.tabIndex=yes?0:-1;document.getElementById(t.getAttribute('aria-controls')).hidden=!yes;});}tabs.forEach((t,i)=>{t.addEventListener('click',()=>activate(t));t.addEventListener('keydown',e=>{let j;if(e.key==='ArrowRight')j=(i+1)%tabs.length;if(e.key==='ArrowLeft')j=(i+tabs.length-1)%tabs.length;if(e.key==='Home')j=0;if(e.key==='End')j=tabs.length-1;if(j!==undefined){e.preventDefault();activate(tabs[j]);tabs[j].focus();}});});
const form=$('#pd-rental'),start=form.elements.start_date,end=form.elements.end_date,qty=form.elements.quantity,rates=all('[data-rate]').map(x=>Number(x.dataset.rate));
const now=new Date(),today=[now.getFullYear(),String(now.getMonth()+1).padStart(2,'0'),String(now.getDate()).padStart(2,'0')].join('-');start.min=today;end.min=today;
function recalc(){
 let result=null;const q=Number(qty.value),validQ=Number.isInteger(q)&&q>=1&&q<=99;
 $('[data-deposit-total]').textContent=validQ?money(Number(form.dataset.deposit)*q):'—';all('[data-document-total]').forEach(e=>e.textContent=validQ?money(Number(form.dataset.docDeposit)*q):'—');
 try{if(!start.value||!end.value)throw Error('Оберіть дати отримання та повернення.');if(start.value<today)throw Error('Дата отримання не може бути в минулому.');result=quote(start.value,end.value,q,rates,Number(form.dataset.extra),form.dataset.weekend==='1'||form.dataset.weekend==='True');$('[data-calc-error]').textContent='';}
 catch(e){$('[data-calc-error]').textContent=start.value||end.value?e.message:'';}
 $('[data-total]').textContent=result?money(result.total):'— грн';$('[data-days]').textContent=result?'Оплачуваних днів: '+result.days:'Оберіть дати';$('[data-unit]').textContent=result?money(result.unit)+' × '+q+' шт. за весь період':'';
 $('[data-buy-tip]').hidden=!(result&&result.unit>=Number(form.dataset.used));$('[data-mobile-cta]').textContent=result?'До оформлення · '+money(result.total):'Обрати дати';return result;
}
form.addEventListener('input',recalc);all('[data-step]').forEach(b=>b.addEventListener('click',()=>{qty.value=Math.min(99,Math.max(1,(Number(qty.value)||1)+Number(b.dataset.step)));recalc();}));
form.addEventListener('submit',e=>{if(!recalc()){e.preventDefault();start.focus();return;}if(!form.dataset.enabled){e.preventDefault();toast('Демонстрація: заявку не надіслано.');}});
$('#pd-purchase').addEventListener('submit',e=>{if(!e.currentTarget.dataset.enabled){e.preventDefault();toast('Демонстрація: товар не додано до кошика.');}});
all('[data-action]').forEach(b=>b.addEventListener('click',()=>{const event=new CustomEvent('mandrivnyk:product-action',{bubbles:true,cancelable:true,detail:{action:b.dataset.action,productId:form.dataset.product}});if(b.dispatchEvent(event))toast('Цю дію ще не підключено.');}));
if(document.body.hasAttribute('data-preview'))document.addEventListener('click',e=>{const link=e.target.closest('a');if(link&&link.getAttribute('href')?.startsWith('/')){e.preventDefault();toast('Посилання на сторінку проєкту: '+link.getAttribute('href'));}});
recalc();
})();
