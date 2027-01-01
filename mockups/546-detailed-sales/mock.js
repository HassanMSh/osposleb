{
const ar=document.documentElement.lang.startsWith('ar'), ALL=9000, SIZE=25, LAST=ALL/SIZE, n=x=>x.toLocaleString('en-US');
const T=ar?{load:'جارٍ تحميل المبيعات…',tot:'جارٍ حساب مجاميع الفترة كاملة…',lines:'جارٍ تحميل أصناف هذا البيع…',exp:'جارٍ تجهيز الملف…',of:(a,b)=>`${a} من ${b}`,note:'يشمل الملف كل مبيعات الفترة. يمكنك متابعة تصفّح التقرير أثناء التجهيز.',cancel:'إلغاء',fail:'تعذّر تحميل المبيعات.',retry:'إعادة المحاولة'}
:{load:'Loading the sales…',tot:'Calculating the totals of the whole period…',lines:'Loading the items of this sale…',exp:'Preparing the file…',of:(a,b)=>`${a} of ${b}`,note:'The file has all sales of the period. You can keep using the report meanwhile.',cancel:'Cancel',fail:'The sales could not be loaded.',retry:'Try again'};
const $=q=>document.querySelector(q), body=$('#table tbody'), sum=$('#report_summary'), info=$('.pagination-info'), foot=info.closest('.fixed-table-pagination'), pager=foot.querySelector('ul.pagination'), toolbar=$('.fixed-table-toolbar'), box=$('#table').closest('.fixed-table-container');
const dir=ar?'rtl':'ltr', spin='<span class="ld-spin"></span>', shown=info.textContent.trim(), open=body.querySelector('tr.detail-view');
// The captured totals belong to 300 sales; the example month has 30 times as many.
const totals=sum.innerHTML.replace(/\d[\d,]*(\.\d\d)?/g,(x,c)=>(Number(x.replace(/,/g,''))*ALL/300).toLocaleString('en-US',{minimumFractionDigits:c?2:0,maximumFractionDigits:c?2:0}));
if(open){const i=open.previousElementSibling.querySelector('.detail-icon i');open.remove();i.className=i.className.replace('minus','plus')}
const rows=body.innerHTML; let page=1, timers=[], exporting=0;
toolbar.insertAdjacentHTML('afterend',`<div class="ld" role="status" hidden>${spin}<span class="ld-text">${T.exp}</span><bdi class="ld-count"></bdi><button type="button" class="btn btn-default btn-sm ld-cancel">${T.cancel}</button><div class="ld-bar"><i></i></div><p class="ld-note">${T.note}</p></div>`);
box.insertAdjacentHTML('beforeend',`<div class="ld-over" hidden><div class="ld-box" dir="${dir}" role="status"></div></div>`);
const ld=$('.ld'), over=$('.ld-over'), inner=$('.ld-box'), later=(f,ms)=>timers.push(setTimeout(f,ms));
function pages(){
  const near=new Set([1,LAST,page-1,page,page+1,...(page<4?[2,3,4,5]:[]),...(page>LAST-3?[LAST-4,LAST-3,LAST-2,LAST-1]:[])]), list=[...near].filter(p=>p>0&&p<=LAST).sort((a,b)=>a-b);
  const li=(p,t,c='')=>`<li class="page-item ${c}"><a class="page-link" data-page="${p}" href="#">${t}</a></li>`; let out=li(Math.max(1,page-1),'‹'), prev=0;
  for(const p of list){if(p-prev>1)out+='<li class="page-item disabled"><a class="page-link">...</a></li>';out+=li(p,p,p===page?'active':'');prev=p}
  pager.innerHTML=out+li(Math.min(LAST,page+1),'›');
  let k=0; info.textContent=shown.replace(/\d+/g,()=>n([(page-1)*SIZE+1,page*SIZE,ALL][k++]));
}
function sales(){body.innerHTML=rows;body.querySelectorAll('tr').forEach(tr=>{const c=tr.children[1];c.textContent=Number(c.textContent)+(page-1)*SIZE});foot.style.visibility='';cover('');pages()}
function cover(kind){over.hidden=!kind;box.classList.toggle('ld-busy',!!kind);over.classList.toggle('ld-fail',kind==='fail');inner.innerHTML=kind==='fail'?`<span class="ld-text">${T.fail}</span><button type="button" class="btn btn-primary btn-sm ld-retry">${T.retry}</button>`:kind?`${spin}<span class="ld-text">${T.load}</span>`:''}
function empty(kind){body.innerHTML='';foot.style.visibility='hidden';cover(kind)}
function sums(busy){sum.innerHTML=busy?`<div class="ld-row ld-sum" role="status">${spin}<span>${T.tot}</span></div>`:totals}
function go(p){page=p;cover('load');later(sales,700)}
function file(count,run){clearInterval(exporting);ld.hidden=false;const set=()=>{$('.ld-count').textContent=T.of(n(count),n(ALL));$('.ld-bar i').style.width=count/ALL*100+'%'};set();if(run)exporting=setInterval(()=>{count+=500;if(count>ALL)return stop();set()},450)}
function stop(){clearInterval(exporting);ld.hidden=true}
function toggle(tr,keep){const i=tr.querySelector('.detail-icon i'),next=tr.nextElementSibling;if(next&&next.matches('.detail-view')){next.remove();i.className=i.className.replace('minus','plus');return}
  i.className=i.className.replace('plus','minus');const d=document.createElement('tr');d.className='detail-view';d.innerHTML=`<td colspan="16"><span class="ld-row" role="status" dir="${dir}"><span class="ld-spin ld-small"></span><span>${T.lines}</span></span></td>`;tr.after(d);if(!keep)later(()=>{if(d.isConnected&&open)d.innerHTML=open.innerHTML},800)}
function play(){empty('load');sums(true);later(sales,1300);later(()=>sums(false),4000)}
document.addEventListener('click',e=>{const t=e.target,a=t.closest('a');if(a)e.preventDefault();
  const p=t.closest('[data-page]'),i=t.closest('.detail-icon'),menu=t.closest('.btn-group');
  document.querySelectorAll('.btn-group.open').forEach(g=>{if(g!==menu)g.classList.remove('open')});if(menu&&t.closest('.dropdown-toggle'))menu.classList.toggle('open');
  if(p&&Number(p.dataset.page)!==page)go(Number(p.dataset.page));else if(i&&!i.closest('.detail-view'))toggle(i.closest('tr'));
  else if(t.closest('.ld-retry'))play();else if(t.closest('.ld-cancel'))stop();else if(t.closest('.export [data-type]')){menu.classList.remove('open');file(500,true)}
  else if(t.closest('th .sortable'))go(1)});
$('.fixed-table-toolbar input[type=search]').addEventListener('change',()=>go(1));
function start(){timers.forEach(clearTimeout);timers=[];stop();page=1;const [mode,theme]=location.hash.slice(1).split('_');document.documentElement.setAttribute('data-ospos-theme',theme||'default');const pick=$('#ospos-theme-select');if(pick){pick.value=theme||'';if(pick.selectedIndex<0)pick.selectedIndex=0}
  if(mode==='play')return play();
  sales();sums(mode==='totals'||mode==='first'||mode==='fail');
  if(mode==='first')empty('load');if(mode==='fail'){empty('fail');sum.innerHTML=''}
  if(mode==='page'){page=2;pages();cover('load')}if(mode==='lines')toggle(body.querySelector('tr'),true);if(mode==='export')file(4500)}
addEventListener('hashchange',start);start();
}
