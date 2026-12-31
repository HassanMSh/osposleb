{
// Daily Sales as one list: a tap on a sale opens its receipt under it, with one print button. Runs after mock.js.
const ar=document.documentElement.lang.startsWith('ar');
const T=ar?{find:'ابحث بالصنف أو المبلغ أو رقم الإيصال',ret:'إرجاع',from:'من الإيصال',cash:'نقدي',card:'بطاقة إئتمانية',day:'طباعة ملخص اليوم',copy:'طباعة نسخة',no:'إيصال رقم',none:'لا يوجد بيع مطابق اليوم',item:'الصنف',qty:'الكمية',sum:'المجموع',vat:'الضريبة',total:'الإجمالي',user:'المستخدم',stamp:'نسخة'}
:{find:'Search by item, amount or receipt number',ret:'Return',from:'from receipt',cash:'Cash',card:'Credit Card',day:'Print day summary',copy:'Print a copy',no:'Receipt no.',none:'No matching sale today',item:'Item',qty:'Qty',sum:'Total',vat:'VAT',total:'Total',user:'User',stamp:'COPY'};
const sales=[
 {no:14,time:'11:20',usd:'$5.00',lbp:'448,000 LL',pay:'cash',vat:'$0.00',items:[['ماء معفى من الضريبة','10','$5.00']]},
 {no:13,time:'10:48',usd:'$15.54',lbp:'1,391,000 LL',pay:'card',vat:'$1.54',items:[['قهوة عربية','3','$10.50'],['عصير تفاح','1','$1.50'],['شوكولاتة','2','$2.00']]},
 {no:11,time:'10:02',usd:'-$5.55',lbp:'-497,000 LL',pay:'cash',from:7,vat:'-$0.55',items:[['أرز فاخر','-1','-$5.00']]},
 {no:9,time:'09:05',usd:'$33.30',lbp:'2,980,000 LL',pay:'cash',vat:'$3.30',items:[['زيت زيتون','4','$24.00'],['خبز عربي','6','$6.00']]},
 {no:7,time:'08:12',usd:'$55.50',lbp:'4,967,000 LL',pay:'cash',vat:'$5.50',items:[['أرز فاخر','8','$40.00'],['لبن كامل الدسم','5','$10.00']]}];
const css=document.createElement('style');
css.textContent=`.day-grid{display:grid;max-width:760px;margin:14px auto 0;color:var(--ospos-text,#333)}
.day-find{margin-bottom:10px;height:42px;font-size:15px}
.day-row{display:grid;grid-template-columns:52px minmax(0,1fr) auto;gap:12px;align-items:center;width:100%;min-height:60px;padding:8px 12px;text-align:start;color:inherit;background:none;border:1px solid var(--ospos-border,#ddd);border-top-width:0}
.day-list>:first-child .day-row{border-top-width:1px}.day-row[aria-expanded=true]{background:var(--ospos-surface-raised,#eef3f6);box-shadow:inset 0 0 0 2px #3498db}.day-row:focus-visible{outline:3px solid #3498db;outline-offset:2px}
.day-row small,.day-row b{display:block}.day-row b{font-size:16px}.day-items{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.day-money{text-align:end}
.day-tag{border:1px solid currentColor;border-radius:3px;padding:0 6px;font-size:12px;margin-inline-end:6px}
.day-side h4{margin:0 0 10px}.day-side .btn{width:100%;min-height:44px;font-size:15px}.day-mark{display:inline-block;border:1px dashed currentColor;padding:0 6px;margin:6px 0}
.day-paper{background:#fff;color:#222;border:1px solid #ccc;padding:16px 14px;margin-top:10px;font-size:13px}.day-paper header{text-align:center;margin-bottom:8px}.day-paper table{width:100%}.day-paper th,.day-paper td{padding:3px 0;text-align:start}.day-paper .end{text-align:end}
.day-paper tfoot tr:first-child td{border-top:1px solid #999;padding-top:6px}.day-paper .sum td{font-weight:bold;font-size:15px}.day-stamp{border:2px solid #222;display:inline-block;padding:0 10px;font-weight:bold;margin-top:4px}
.day-side{max-width:380px;margin:auto;padding:14px 12px 22px}@media(max-width:800px){.day-items{white-space:normal}}`;
document.head.append(css);
const el=(tag,cls,...kids)=>{const e=document.createElement(tag); if(cls) e.className=cls; e.append(...kids); return e};
const ltr=t=>{const b=el('bdi','',t); b.dir='ltr'; return b}, name=t=>{const b=el('bdi','',t); b.dir='auto'; return b};

document.getElementById('sales-print-button').lastChild.textContent=T.day;
document.getElementById('payment_summary').remove();
document.querySelectorAll('.sales-period-tile').forEach(t=>t.parentNode.style.cssText='max-width:760px;margin:12px auto');
document.getElementById('drawer-working').nextElementSibling.remove(); document.getElementById('drawer-working').remove();

const find=el('input','form-control day-find'); find.type='search'; find.id='find-sale'; find.placeholder=T.find; find.setAttribute('aria-label',T.find);
const list=el('div','day-list'), none=el('p','',T.none), side=el('div','day-side'), grid=el('div','day-grid',find,list,none); none.hidden=true;
document.getElementById('table_holder').replaceChildren(grid);

const receipt=s=>{const print=el('button','btn btn-info',el('span','glyphicon glyphicon-print'),' '+T.copy); print.type='button';
 const cells=(...v)=>el('tr','',...v.map((x,i)=>el('td',i===2?'end':'',x)));
 const foot=(k,v,cls)=>{const a=el('td','',k); a.colSpan=2; return el('tr',cls||'',a,el('td','end',ltr(v)))};
 side.replaceChildren(print,
  el('div','day-paper',el('header','',el('strong','','OSPOS Test Shop'),el('div','',T.no+' ',ltr(String(s.no)),s.from?` — ${T.ret} ${T.from} ${s.from}`:''),el('div','',ltr('12/31/2026 '+s.time)),el('div','',T.user+': ',name('كاشير واحد')),el('div','day-stamp',T.stamp)),
   el('table','',el('thead','',el('tr','',el('th','',T.item),el('th','',T.qty),el('th','end',T.sum))),el('tbody','',...s.items.map(([n,q,m])=>cells(name(n),ltr(q),ltr(m)))),
    el('tfoot','',foot(T.vat,s.vat),foot(T.total,s.usd,'sum'),foot('',s.lbp),foot(T[s.pay],s.usd)))))};
const choose=s=>{const shut=s.row.getAttribute('aria-expanded')==='true'; sales.forEach(x=>x.row.setAttribute('aria-expanded',x===s&&!shut)); side.remove(); if(!shut){receipt(s); s.box.append(side)}};
sales.forEach(s=>{const what=el('div','day-items'); s.items.forEach(([n,q],i)=>what.append(i?(ar?'، ':', '):'',name(n),' ×',ltr(q.replace('-',''))));
 const low=el('small',''); if(s.from) low.append(el('span','day-tag',`${T.ret} ${T.from} ${s.from}`)); low.append(T.no+' ',ltr(String(s.no)),' · ',T[s.pay]);
 s.row=el('button','day-row',el('b','',ltr(s.time)),el('div','',what,low),el('div','day-money',el('b','',ltr(s.usd)),el('small','',ltr(s.lbp)))); s.row.type='button'; s.row.setAttribute('aria-expanded',false); s.row.addEventListener('click',()=>choose(s));
 s.box=el('div','',s.row); list.append(s.box)});
find.addEventListener('input',()=>{const q=find.value.trim().replace(/[$,]/g,''); const hits=sales.filter(s=>{const hit=[s.no,s.time,s.usd.replace('$',''),s.lbp.replace(/,/g,''),...s.items.map(i=>i[0])].some(v=>String(v).includes(q)); s.box.hidden=!hit; return hit});
 none.hidden=hits.length>0;});
}
