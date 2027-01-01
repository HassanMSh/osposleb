{
// Turns the captured OSPOS page into the proposed one. Figures are from a test shop with made-up sales.
const root = document.documentElement, ar = root.lang.startsWith('ar');
const T = ar ? {show:'عرض المبيعات', all:'كل المستخدمين', today:'اليوم', cash:'نقدي', card:'بطاقة إئتمانية', total:'المجموع', user:'المستخدم', rows:n=>`عرض 1 إلى ${n} من ${n} صفوف`}
 : {show:'Show sales', all:'All users', today:'Today', cash:'Cash', card:'Credit Card', total:'Total', user:'User', rows:n=>`Showing 1 to ${n} of ${n} rows`};
const c1='كاشير واحد', c2='كاشير اثنان', m='مدير مبيعات';
const F = {
 '': {before:'$274.00',sold:'$303.59',cost:'$167.00',p1:'$107.00',p2:'$136.59',lbp:'27,172,000 LL'},
 [c1]: {before:'$94.00',sold:'$103.79',cost:'$57.00',p1:'$37.00',p2:'$46.79',lbp:'9,289,000 LL',cash:'$88.25',card:'$15.54',drawer:'$80.25',row:['$88.25','$0.00','$8.00','$80.25']},
 [c2]: {before:'$120.00',sold:'$133.20',cost:'$70.00',p1:'$50.00',p2:'$63.20',lbp:'11,922,000 LL',cash:'$133.20',row:['$133.20','$0.00','$0.00','$133.20']},
 [m]: {before:'$60.00',sold:'$66.60',cost:'$40.00',p1:'$20.00',p2:'$26.60',lbp:'5,961,000 LL',cash:'$66.60',row:['$66.60','$60.00','$0.00','$6.60']},
};
F[''].cash='$288.05'; F[''].card='$15.54'; F[''].row=['$288.05','$60.00','$8.00','$220.05'];
const $=s=>document.querySelector(s), $$=s=>[...document.querySelectorAll(s)], set=(id,v)=>{const e=document.getElementById(id); if(e) e.textContent=v};
const theme=()=>{const t=location.hash.slice(1); t==='dark'?root.setAttribute('data-ospos-theme','dark'):root.removeAttribute('data-ospos-theme')};
theme(); addEventListener('hashchange',theme);
document.addEventListener('click',e=>{if(e.target.closest('a,button')) e.preventDefault()});
$('.ospos-theme-switch').previousElementSibling.remove(); $('.ospos-theme-switch').remove(); $('#footer')?.remove();
$('#daterangepicker').value='12/31/2026 - 12/31/2026';

const title=document.createElement('h3'); title.id='sales-page-title'; title.style.cssText='margin:4px 0 12px';
$('.sales-period-controls').before(title);
const setTitle=who=>{title.innerHTML=''; const parts=[T.show, who||T.all, `${T.today} 12/31/2026`];
 parts.forEach((p,i)=>{if(i) title.append(' — '); const b=document.createElement('bdi'); b.textContent=p; title.append(b)})};

const body=[...$('#table').tBodies[0].rows], last=body.pop();
const list=who=>{let n=0; body.forEach(r=>{const hit=!who||r.textContent.includes(who); r.hidden=!hit; n+=hit});
 [...last.cells].forEach(c=>{if(/\d/.test(c.textContent)&&!/^\D*0\.00$/.test(c.textContent)) c.textContent=F[who].sold});
 const info=$('.pagination-info'); if(info) info.textContent=T.rows(n);
 const s=$('#payment_summary'); s.innerHTML='<div id="report_summary"></div>';
 [[T.card,F[who].card],[T.cash,F[who].cash],[T.total,F[who].sold]].filter(x=>x[1]).forEach(([k,v])=>{const d=document.createElement('div'); d.className='summary_row'; d.append(k+': '); const b=document.createElement('bdi'); b.dir='ltr'; b.textContent=v; d.append(b); s.firstChild.append(d)})};
const figures=who=>{const f=F[who]; set('sales-period-sales-before-vat',f.before); set('sales-period-sales-with-vat',f.sold); set('sales-period-item-cost',f.cost);
 set('sales-period-profit-before-vat',f.p1); set('sales-period-profit-with-vat',f.p2); set('sales-period-sold',f.sold); set('sales-period-sold-lbp',f.lbp);
 ['bought','expenses','net'].forEach(k=>{const t=$('#sales-period-'+k)?.closest('.sales-period-tile'); if(t) t.style.display=who?'none':''});
 [...$('#sales-period-drawer-body').rows].forEach(r=>r.hidden=!!who&&!r.textContent.includes(who));
 ['cash-in','receivings','expenses','total'].forEach((k,i)=>set('sales-period-drawer-'+k,f.row[i]))};
{
 const sel=document.createElement('select'); sel.id='user-filter'; sel.className='form-control input-sm'; sel.setAttribute('aria-label',T.user); sel.style.cssText='width:auto;display:inline-block;min-width:150px';
 [['',T.all],[c2,c2],[c1,c1],[m,m]].forEach(([v,t])=>sel.add(new Option(t,v)));
 $('#toolbar .bootstrap-select').replaceWith(sel);
 const go=()=>{setTitle(sel.value); list(sel.value); figures(sel.value)}; sel.addEventListener('change',go); go();
}
{
 // No $ button: a tap on a row opens its receipt under it. The edit button stays.
 const t=$('#table'); [...t.rows].forEach(r=>{const c=r.querySelector('.glyphicon-usd')?.closest('td')||r.cells[10]; c?.remove()});
 const W=ar?{no:'إيصال رقم',item:'الصنف',qty:'الكمية',sum:'المجموع',vat:'الضريبة',copy:'طباعة نسخة',mark:'نسخة'}:{no:'Receipt no.',item:'Item',qty:'Qty',sum:'Total',vat:'VAT',copy:'Print a copy',mark:'COPY'};
 const sold={7:['أرز فاخر','10','$50.00','$5.50'],8:['أرز فاخر','20','$100.00','$11.00'],9:['زيت زيتون','5','$30.00','$3.30'],10:['زيت زيتون','10','$60.00','$6.60'],11:['قهوة عربية','4','$14.00','$1.54'],12:['لبن كامل الدسم','10','$20.00','$2.20'],13:['ماء معفى من الضريبة','10','$5.00','$0.00'],14:['أرز فاخر','-1','-$5.00','-$0.55']};
 const css=document.createElement('style'); css.textContent='.sale-row{cursor:pointer}.sale-row:focus-visible{outline:3px solid #3498db;outline-offset:-3px}.sale-paper{background:#fff;color:#222;border:1px solid #ccc;max-width:360px;margin:10px auto;padding:14px;text-align:start}.sale-paper table{width:100%}.sale-paper td,.sale-paper th{padding:3px 0!important;text-align:start!important;color:#222!important;border:0!important;background:none!important;unicode-bidi:normal!important;direction:inherit!important}.sale-paper th:last-child,.sale-paper td:last-child{text-align:end!important}.sale-paper b.copy-mark{border:2px solid #222;padding:0 10px}'; document.head.append(css);
 const line=(tag,...v)=>{const r=document.createElement('tr'); v.forEach(x=>{const c=document.createElement(tag), b=document.createElement('bdi'); b.dir='auto'; b.textContent=x; c.append(b); r.append(c)}); return r};
 const open=r=>{const was=r.nextElementSibling?.classList.contains('sale-open'); $('.sale-open')?.remove(); if(was) return;
  const no=r.cells[1].textContent.trim(), [name,q,sum,vat]=sold[no], box=document.createElement('tr'), td=document.createElement('td'), p=document.createElement('div'), table=document.createElement('table'), print=document.createElement('button');
  print.type='button'; print.className='btn btn-info btn-block'; print.innerHTML='<span class="glyphicon glyphicon-print"></span> '; print.append(W.copy);
  const head=document.createElement('p'); head.style.textAlign='center'; head.innerHTML='<strong>OSPOS Test Shop</strong><br>'; head.append(`${W.no} ${no}`,document.createElement('br'),r.cells[2].textContent.trim(),document.createElement('br'),r.cells[3].textContent.trim(),document.createElement('br')); const m=document.createElement('b'); m.className='copy-mark'; m.textContent=W.mark; head.append(m);
  table.append(line('th',W.item,W.qty,W.sum),line('td',name,q,sum),line('td',W.vat,'',vat),line('th',W.sum,'',r.cells[4].textContent.trim()));
  p.className='sale-paper'; p.dir=table.dir=ar?'rtl':'ltr'; p.append(print,head,table); td.colSpan=r.cells.length; td.append(p); box.className='sale-open'; box.append(td); r.after(box)};
 body.forEach(r=>{r.classList.add('sale-row'); r.tabIndex=0; r.addEventListener('click',e=>{if(!e.target.closest('input,a,label,.bs-checkbox')) open(r)}); r.addEventListener('keydown',e=>{if(e.key==='Enter'&&e.target===r) open(r)})});
 $('#user-filter').addEventListener('change',()=>$('.sale-open')?.remove());
}
}
