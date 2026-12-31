{
// Turns the captured OSPOS page into the proposed one. Figures are from a test shop with made-up sales.
const root = document.documentElement, ar = root.lang.startsWith('ar'), daily = document.body.dataset.page === 'daily';
const T = ar ? {daily:'المبيع اليومي', show:'عرض المبيعات', all:'كل المستخدمين', today:'اليوم', drawer:'نقد الدرج', cash:'نقدي', card:'بطاقة إئتمانية', total:'المجموع', user:'المستخدم', rows:n=>`عرض 1 إلى ${n} من ${n} صفوف`}
 : {daily:'Daily Sales', show:'Show sales', all:'All users', today:'Today', drawer:'Drawer cash', cash:'Cash', card:'Credit Card', total:'Total', user:'User', rows:n=>`Showing 1 to ${n} of ${n} rows`};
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
const setTitle=who=>{title.innerHTML=''; const parts=[daily?T.daily:T.show, who||T.all, `${T.today} 12/31/2026`];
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
if(daily){
 setTitle(c1); list(c1); figures(c1);
 $('.sales-period-controls').remove(); $('#sales-period-item-profit-title').nextElementSibling.remove(); $('#sales-period-item-profit-title').remove(); $('#sales-period-totals-title').remove();
 const tile=$('#sales-period-bought').closest('.sales-period-tile'); tile.style.display=''; tile.querySelector('span').textContent=T.drawer; set('sales-period-bought',F[c1].drawer);
 ['expenses','net'].forEach(k=>$('#sales-period-'+k).closest('.sales-period-tile').remove());
 // Proposal, question 2: how the drawer amount is worked out.
 const how=document.createElement('small'); how.id='drawer-working';
 const words=ar?['نقد مقبوض','مشتريات','مصاريف']:['cash in','merchants','expenses'];
 ['$88.25','$0.00','$8.00'].forEach((v,i)=>{if(i) how.append(' − '); const b=document.createElement('bdi'); b.dir='ltr'; b.textContent=v; how.append(b,' '+words[i])});
 const mark=document.createElement('small'); mark.textContent=ar?'اقتراح - السؤال 2':'Proposal - question 2'; mark.style.cssText='display:inline-block;border:1px dashed currentColor;padding:0 6px;margin-top:4px';
 tile.append(how,mark);
 $('.sales-period-drawer').remove(); $('#toolbar').remove();
 const head=[...$('#table').tHead.rows[0].cells], drop=head.map((h,i)=>['checkbox','invoice','receipt','edit'].includes(h.dataset.field)?i:-1).filter(i=>i>=0).reverse();
 [...$('#table').rows].forEach(r=>drop.forEach(i=>r.cells[i]?.remove()));
}else{
 const sel=document.createElement('select'); sel.id='user-filter'; sel.className='form-control input-sm'; sel.setAttribute('aria-label',T.user); sel.style.cssText='width:auto;display:inline-block;min-width:150px';
 [['',T.all],[c2,c2],[c1,c1],[m,m]].forEach(([v,t])=>sel.add(new Option(t,v)));
 $('#toolbar .bootstrap-select').replaceWith(sel);
 const go=()=>{setTitle(sel.value); list(sel.value); figures(sel.value)}; sel.addEventListener('change',go); go();
}
}
