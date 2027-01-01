{
const ar=document.documentElement.lang.startsWith('ar'), ALL=9000, n=x=>x.toLocaleString('en-US');
const T=ar?{load:'جارٍ تحميل المبيعات…',first:'جارٍ إعداد التقرير…',of:(a,b)=>`${a} من ${b}`,note:'يمكنك تصفّح المبيعات المحمَّلة الآن. يعمل البحث والترتيب والتصدير بعد اكتمال التحميل.',fail:'تعذّر تحميل بقية المبيعات.',failNote:'المبيعات الظاهرة غير كاملة. يتابع زر «إعادة المحاولة» من حيث توقّف التحميل.',retry:'إعادة المحاولة',lines:'جارٍ تحميل أصناف هذا البيع…',tot:'تظهر المجاميع بعد اكتمال التحميل'}
:{load:'Loading the sales…',first:'Preparing the report…',of:(a,b)=>`${a} of ${b}`,note:'You can look through the loaded sales now. Search, sorting and export work when all are loaded.',fail:'The rest of the sales could not be loaded.',failNote:'The sales shown are not complete. "Try again" goes on from where the loading stopped.',retry:'Try again',lines:'Loading the items of this sale…',tot:'The totals show when everything is loaded'};
const $=q=>document.querySelector(q), holder=$('#table_holder'), body=$('#table tbody'), sum=$('#report_summary'), info=$('.pagination-info'), foot=info.closest('.fixed-table-pagination'), search=$('.fixed-table-toolbar input[type=search],.fixed-table-toolbar .search input'), exp=$('.fixed-table-toolbar .export button');
const rows=body.innerHTML, totals=sum.innerHTML, shown=info?info.textContent:'', open=body.querySelector('tr.detail-view'); let timer=0;
if(open){const first=open.previousElementSibling.querySelector('.detail-icon i');open.remove();if(first)first.className=first.className.replace('minus','plus')}
const closed=body.innerHTML;
$('.fixed-table-toolbar').insertAdjacentHTML('afterend',`<div class="ld" role="status" hidden><span class="ld-spin"></span><span class="ld-text"></span><bdi class="ld-count"></bdi><button type="button" class="btn btn-primary btn-sm ld-retry">${T.retry}</button><div class="ld-bar"><i></i></div><p class="ld-note"></p></div>`);
const ld=$('.ld'), part=c=>ld.querySelector(c);
function show(mode,count){
  const busy=mode==='first'||mode==='groups', wait=busy||mode==='fail';
  ld.hidden=!wait; holder.classList.toggle('ld-wait',wait); ld.classList.toggle('ld-fail',mode==='fail');
  search.disabled=exp.disabled=wait; part('.ld-spin').hidden=!busy; part('.ld-retry').hidden=mode!=='fail'; part('.ld-bar').hidden=mode==='first';
  part('.ld-text').textContent=mode==='first'?T.first:mode==='fail'?T.fail:T.load;
  part('.ld-count').textContent=mode==='first'?'':T.of(n(count),n(ALL)); part('.ld-bar i').style.width=count/ALL*100+'%';
  part('.ld-note').textContent=mode==='first'?'':mode==='fail'?T.failNote:T.note;
  foot.style.visibility=mode==='first'?'hidden':''; body.innerHTML=mode==='first'?'':closed;
  if(info)info.textContent=shown.replace(/\d+(?=\D*$)/,n(wait?count:ALL));
  sum.innerHTML=wait?`<div class="summary_row">${T.tot}</div>`:totals;
}
function groups(from){clearTimeout(timer);let c=from;show('groups',c);const step=()=>{c+=500;if(c>=ALL)return show('done',ALL);const p=body.innerHTML;show('groups',c);body.innerHTML=p;timer=setTimeout(step,450)};timer=setTimeout(step,450)}
function lines(tr){const d=document.createElement('tr');d.className='detail-view';d.innerHTML=`<td colspan="16"><span class="ld-row" role="status" dir="${ar?"rtl":"ltr"}"><span class="ld-spin ld-small"></span><span>${T.lines}</span></span></td>`;tr.after(d);return d}
function toggle(tr,keep){const i=tr.querySelector('.detail-icon i'),next=tr.nextElementSibling;if(next&&next.matches('.detail-view')){next.remove();i.className=i.className.replace('minus','plus');return}i.className=i.className.replace('plus','minus');const d=lines(tr);if(!keep)setTimeout(()=>{if(d.isConnected&&open)d.innerHTML=open.innerHTML},900)}
document.addEventListener('click',e=>{const a=e.target.closest('a');if(a)e.preventDefault();const i=e.target.closest('.detail-icon');if(i&&!i.closest('.detail-view'))toggle(i.closest('tr'));if(e.target.closest('.ld-retry'))groups(4500)});
function start(){clearTimeout(timer);const [mode,theme]=location.hash.slice(1).split('_');document.documentElement.setAttribute('data-ospos-theme',theme||'default');const pick=$('#ospos-theme-select');if(pick){pick.value=theme||'';if(pick.selectedIndex<0)pick.selectedIndex=0};
  if(mode==='play'){show('first',0);timer=setTimeout(()=>groups(500),1800)}
  else if(mode==='groups')show('groups',1500); else if(mode==='lines'){show('done',ALL);toggle(body.querySelector('tr'),true)} else show(mode||'done',mode==='fail'?4500:ALL)}
addEventListener('hashchange',start);start();
}
