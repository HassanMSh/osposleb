{
// The suggested Daily Sales: a short list, and a row that opens to show the items and one print button. Runs after mock.js.
const ar=document.documentElement.lang.startsWith('ar');
const T=ar?{no:'رقم الإيصال',time:'الوقت',amount:'المبلغ',pay:'طريقة الدفع',ret:'إرجاع',cash:'نقدي',card:'بطاقة إئتمانية',day:'طباعة ملخص اليوم',copy:'طباعة نسخة من الإيصال',note:'تظهر كلمة «نسخة» على الإيصال، وتُسجَّل الطباعة باسم المستخدم.',find:'بحث برقم الإيصال',mark:'اقتراح - السؤال 1',none:'لا يوجد إيصال بهذا الرقم اليوم'}
:{no:'Receipt no.',time:'Time',amount:'Amount',pay:'Payment',ret:'Return',cash:'Cash',card:'Credit Card',day:'Print day summary',copy:'Print a copy of the receipt',note:'The receipt is marked COPY, and the print is logged with the user\'s name.',find:'Search by receipt number',mark:'Proposal - question 1',none:'No receipt with this number today'};
const sales=[[14,'11:20','-$5.55','-497,000 LL','cash',[['أرز فاخر','-1','-$5.00']],'-$0.55'],[13,'10:48','$5.00','448,000 LL','cash',[['ماء معفى من الضريبة','10','$5.00']],'$0.00'],[11,'10:02','$15.54','1,391,000 LL','card',[['قهوة عربية','4','$14.00']],'$1.54'],[9,'09:05','$33.30','2,980,000 LL','cash',[['زيت زيتون','5','$30.00']],'$3.30'],[7,'08:12','$55.50','4,967,000 LL','cash',[['أرز فاخر','10','$50.00']],'$5.50']];
const css=document.createElement('style');
css.textContent=`.day-row{display:grid;grid-template-columns:20px 1.1fr 1fr 1.6fr 1.4fr;gap:10px;align-items:center;width:100%;min-height:48px;padding:6px 12px;text-align:start;background:none;border:0;color:inherit}
.day-sale{border:1px solid var(--ospos-border,#ddd);border-top:0;color:var(--ospos-text,#333)}.day-sale:nth-of-type(odd){background:var(--ospos-surface-raised,#f9f9f9)}
.day-head{font-weight:bold;border-top:1px solid var(--ospos-border,#ddd);min-height:40px}.day-row:focus-visible{outline:3px solid #3498db;outline-offset:-3px}
.day-row small{display:block}.day-open{padding:4px 42px 14px;padding-inline-end:12px}.day-open table{width:auto;min-width:min(100%,420px);margin-bottom:10px}.day-open td{padding:4px 0;padding-inline-end:24px}
.day-tag{border:1px solid currentColor;border-radius:3px;padding:0 6px;font-size:12px;margin-inline-start:6px;white-space:nowrap}.day-mark{display:inline-block;border:1px dashed currentColor;padding:0 6px;margin-inline-start:8px}
@media(max-width:600px){.day-row{grid-template-columns:14px 1fr 1fr 1.7fr 1.2fr;gap:6px;padding:6px}.day-open{padding-inline-start:20px}}`;
document.head.append(css);
const el=(tag,cls,text)=>{const e=document.createElement(tag); if(cls) e.className=cls; if(text!=null) e.textContent=text; return e};
const ltr=t=>{const b=el('bdi','',t); b.dir='ltr'; return b};
document.getElementById('sales-print-button').lastChild.textContent=T.day;
const holder=document.getElementById('table_holder'); holder.innerHTML='';
const find=el('input','form-control input-sm'); find.type='search'; find.id='find-receipt'; find.placeholder=T.find; find.setAttribute('aria-label',T.find); find.style.cssText='max-width:260px;margin:14px 0 10px'; holder.append(find);
const head=el('div','day-sale day-row day-head'); head.append(el('span'),...[T.no,T.time,T.amount,T.pay].map(t=>el('span','',t))); holder.append(head);
const none=el('p','',T.none); none.hidden=true;
const rows=sales.map(([no,time,amount,lbp,pay,items,vat],i)=>{
 const box=el('div','day-sale'), row=el('button','day-row'), open=el('div','day-open'); row.type='button';
 const arrow=el('span','glyphicon'), num=el('span'), sum=el('span'), low=el('small'); num.append(ltr(String(no))); if(no===14) num.append(el('span','day-tag',T.ret));
 sum.append(ltr(amount)); low.append(ltr(lbp)); sum.append(low); const t=el('span'); t.append(ltr(time)); row.append(arrow,num,t,sum,el('span','',T[pay]));
 const table=el('table'); [...items,['VAT','',vat]].forEach(r=>{const tr=table.insertRow(); r.forEach((v,k)=>tr.insertCell().append(k?ltr(v):el('bdi','',v==='VAT'&&ar?'الضريبة':v)))});
 const print=el('button','btn btn-info btn-sm'); print.type='button'; print.append(el('span','glyphicon glyphicon-print'),' '+T.copy);
 open.append(table,print,el('small','day-mark',T.mark),el('div','small',T.note));
 const show=on=>{open.hidden=!on; row.setAttribute('aria-expanded',on); arrow.className='glyphicon glyphicon-'+(on?'chevron-down':ar?'chevron-left':'chevron-right')};
 row.addEventListener('click',()=>{const on=open.hidden; rows.forEach(r=>r.show(false)); show(on)}); show(i===4);
 box.append(row,open); holder.append(box); return {box,show,no}});
holder.append(none);
find.addEventListener('input',()=>{let n=0; rows.forEach(r=>{const hit=String(r.no).includes(find.value.trim()); r.box.hidden=!hit; n+=hit}); none.hidden=n>0});
}
