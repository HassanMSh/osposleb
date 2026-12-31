{
// Daily Sales built around what a cashier does: print the last receipt again, find a sale by what was bought, close the drawer. Runs after mock.js.
const ar=document.documentElement.lang.startsWith('ar');
const T=ar?{find:'ابحث بالصنف أو المبلغ أو رقم الإيصال',ret:'إرجاع',from:'من الإيصال',part:'أُرجع جزء منه',cash:'نقدي',card:'بطاقة إئتمانية',day:'طباعة ملخص اليوم',copy:'طباعة نسخة',last:'آخر إيصال',no:'إيصال رقم',note:'تظهر كلمة «نسخة» على الإيصال، وتُسجَّل الطباعة باسم المستخدم.',mark:'اقتراح - السؤال 1',none:'لا يوجد بيع مطابق اليوم',counts:'4 مبيعات، 1 إرجاع',cards:'دفعة واحدة بالبطاقة',item:'الصنف',qty:'الكمية',sum:'المجموع',vat:'الضريبة',total:'الإجمالي',user:'المستخدم',stamp:'نسخة',list:'مبيعات اليوم'}
:{find:'Search by item, amount or receipt number',ret:'Return',from:'from receipt',part:'Partly returned',cash:'Cash',card:'Credit Card',day:'Print day summary',copy:'Print a copy',last:'Last receipt',no:'Receipt no.',note:'The receipt is marked COPY, and the print is logged with the user\'s name.',mark:'Proposal - question 1',none:'No matching sale today',counts:'4 sales, 1 return',cards:'1 card payment',item:'Item',qty:'Qty',sum:'Total',vat:'VAT',total:'Total',user:'User',stamp:'COPY',list:'Sales of today'};
const sales=[
 {no:14,time:'11:20',usd:'-$5.55',lbp:'-497,000 LL',pay:'cash',from:7,vat:'-$0.55',items:[['أرز فاخر','-1','-$5.00']]},
 {no:13,time:'10:48',usd:'$5.00',lbp:'448,000 LL',pay:'cash',vat:'$0.00',items:[['ماء معفى من الضريبة','10','$5.00']]},
 {no:11,time:'10:02',usd:'$15.54',lbp:'1,391,000 LL',pay:'card',vat:'$1.54',items:[['قهوة عربية','3','$10.50'],['عصير تفاح','1','$1.50'],['شوكولاتة','2','$2.00']]},
 {no:9,time:'09:05',usd:'$33.30',lbp:'2,980,000 LL',pay:'cash',vat:'$3.30',items:[['زيت زيتون','4','$24.00'],['خبز عربي','6','$6.00']]},
 {no:7,time:'08:12',usd:'$55.50',lbp:'4,967,000 LL',pay:'cash',part:true,vat:'$5.50',items:[['أرز فاخر','8','$40.00'],['لبن كامل الدسم','5','$10.00']]}];
const css=document.createElement('style');
css.textContent=`.day-grid{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:20px;align-items:start;margin-top:14px;color:var(--ospos-text,#333)}
.day-find{margin-bottom:10px;height:42px;font-size:15px}
.day-row{display:grid;grid-template-columns:52px minmax(0,1fr) auto;gap:12px;align-items:center;width:100%;min-height:60px;padding:8px 12px;text-align:start;color:inherit;background:none;border:1px solid var(--ospos-border,#ddd);border-top-width:0}
.day-list>:first-child .day-row{border-top-width:1px}.day-row[aria-pressed=true]{background:var(--ospos-surface-raised,#eef3f6);box-shadow:inset 0 0 0 2px #3498db}.day-row:focus-visible{outline:3px solid #3498db;outline-offset:2px}
.day-row small,.day-row b{display:block}.day-row b{font-size:16px}.day-items{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.day-money{text-align:end}
.day-tag{border:1px solid currentColor;border-radius:3px;padding:0 6px;font-size:12px;margin-inline-end:6px}
.day-side h4{margin:0 0 10px}.day-side .btn{width:100%;min-height:44px;font-size:15px}.day-mark{display:inline-block;border:1px dashed currentColor;padding:0 6px;margin:6px 0}
.day-paper{background:#fff;color:#222;border:1px solid #ccc;padding:16px 14px;margin-top:10px;font-size:13px}.day-paper header{text-align:center;margin-bottom:8px}.day-paper table{width:100%}.day-paper th,.day-paper td{padding:3px 0;text-align:start}.day-paper .end{text-align:end}
.day-paper tfoot tr:first-child td{border-top:1px solid #999;padding-top:6px}.day-paper .sum td{font-weight:bold;font-size:15px}.day-stamp{border:2px solid #222;display:inline-block;padding:0 10px;font-weight:bold;margin-top:4px}
@media(max-width:800px){.day-grid{grid-template-columns:minmax(0,1fr)}.day-side{padding:12px 0 18px}.day-items{white-space:normal}}`;
document.head.append(css);
const el=(tag,cls,...kids)=>{const e=document.createElement(tag); if(cls) e.className=cls; e.append(...kids); return e};
const ltr=t=>{const b=el('bdi','',t); b.dir='ltr'; return b}, name=t=>{const b=el('bdi','',t); b.dir='auto'; return b};

document.getElementById('sales-print-button').lastChild.textContent=T.day;
document.getElementById('payment_summary').remove();
const tiles=document.querySelectorAll('.sales-period-tile'); tiles[0].append(el('small','',T.counts));
const card=el('div','sales-period-tile',el('span','',T.card),el('strong','',ltr('$15.54')),el('small','',T.cards)); tiles[1].after(card);

const find=el('input','form-control day-find'); find.type='search'; find.id='find-sale'; find.placeholder=T.find; find.setAttribute('aria-label',T.find);
const list=el('div','day-list'), none=el('p','',T.none), side=el('div','day-side'), grid=el('div','day-grid',el('div','',find,list,none),side); none.hidden=true;
document.getElementById('table_holder').replaceChildren(grid);

const receipt=s=>{const print=el('button','btn btn-info',el('span','glyphicon glyphicon-print'),' '+T.copy); print.type='button';
 const cells=(...v)=>el('tr','',...v.map((x,i)=>el('td',i===2?'end':'',x)));
 const foot=(k,v,cls)=>{const a=el('td','',k); a.colSpan=2; return el('tr',cls||'',a,el('td','end',ltr(v)))};
 side.replaceChildren(el('h4','',s===sales[0]?T.last+' — ':'',T.no+' ',ltr(String(s.no))),print,el('small','day-mark',T.mark),el('div','small',T.note),
  el('div','day-paper',el('header','',el('strong','','OSPOS Test Shop'),el('div','',T.no+' ',ltr(String(s.no)),s.from?` — ${T.ret} ${T.from} ${s.from}`:''),el('div','',ltr('12/31/2026 '+s.time)),el('div','',T.user+': ',name('كاشير واحد')),el('div','day-stamp',T.stamp)),
   el('table','',el('thead','',el('tr','',el('th','',T.item),el('th','',T.qty),el('th','end',T.sum))),el('tbody','',...s.items.map(([n,q,m])=>cells(name(n),ltr(q),ltr(m)))),
    el('tfoot','',foot(T.vat,s.vat),foot(T.total,s.usd,'sum'),foot('',s.lbp),foot(T[s.pay],s.usd)))))};
const narrow=matchMedia('(max-width:800px)');
let current=sales[0];
const place=()=>narrow.matches?current.box.append(side):grid.append(side);
const choose=s=>{current=s; sales.forEach(x=>x.row.setAttribute('aria-pressed',x===s)); receipt(s); place()};
sales.forEach(s=>{const what=el('div','day-items'); s.items.forEach(([n,q],i)=>what.append(i?(ar?'، ':', '):'',name(n),' ×',ltr(q.replace('-',''))));
 const low=el('small',''); if(s.from) low.append(el('span','day-tag',`${T.ret} ${T.from} ${s.from}`)); if(s.part) low.append(el('span','day-tag',T.part)); low.append(T.no+' ',ltr(String(s.no)),' · ',T[s.pay]);
 s.row=el('button','day-row',el('b','',ltr(s.time)),el('div','',what,low),el('div','day-money',el('b','',ltr(s.usd)),el('small','',ltr(s.lbp)))); s.row.type='button'; s.row.addEventListener('click',()=>choose(s));
 s.box=el('div','',s.row); list.append(s.box)});
choose(sales[0]); narrow.addEventListener('change',place);
find.addEventListener('input',()=>{const q=find.value.trim().replace(/[$,]/g,''); const hits=sales.filter(s=>{const hit=[s.no,s.time,s.usd.replace('$',''),s.lbp.replace(/,/g,''),...s.items.map(i=>i[0])].some(v=>String(v).includes(q)); s.box.hidden=!hit; return hit});
 none.hidden=hits.length>0; side.hidden=!hits.length; if(hits.length&&!hits.includes(current)) choose(hits[0])});
}
