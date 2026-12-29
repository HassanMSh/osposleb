"""Repeats each suspected app error alone on the clean shop. Usage: python3 proof.py [clean|main]"""
import json, re, sys
from lib import Refused, Session, Shop, at, shop_name
s = Shop(shop_name(sys.argv, "clean")); s.set_clock(at("2026-11-02 10:00:00")); C = Session(s, "cashier1"); C.login(); K = Session(s, "keeper"); K.login(); A = Session(s, "admin"); A.login()
plain = lambda h: re.sub(r"\s+", " ", re.sub(r"<script.*?</script>|<style.*?</style>|<[^>]+>", " ", h, flags=re.S))

def pay(page):
    """Pays the amount due and returns the receipt number."""
    d = re.search(r'value="([^"]*)"', re.search(r'<input[^>]*name="amount_tendered"[^>]*>', page)[0])[1]; h = C.post("/sales/addPaymentAndComplete", {"amount_tendered": d}); return int(re.search(r'id="sale_id">[^<]*?(\d+)\s*</div>', h)[1])
def sale(lines):
    """Sells (barcode, quantity, discount) lines."""
    C.post("/sales/cancel"); C.post("/sales/changeMode", {"mode": "sale"})
    for b, _, _ in lines: h = C.post("/sales/add", {"item": b})
    for n, (b, q, d) in enumerate(lines, 1):
        price = re.search(r'value="([^"]*)"', re.search(rf'<input[^>]*name="price"[^>]*form="cart_{n}"[^>]*>', h)[0])[1]
        if q != 1 or d: h = C.post(f"/sales/editItem/{n}", {"quantity": q, "discount": d, "discount_type": 0, "location": 1, "price": price, "description": "", "serialnumber": ""})
    return pay(h)
def show(i):
    """The saved totals of a sale."""
    return s.sql(f"SELECT s.sale_id,s.lbp_total,(SELECT SUM(payment_amount) FROM ospos_sales_payments p WHERE p.sale_id=s.sale_id),(SELECT SUM(sale_tax_amount) FROM ospos_sales_taxes t WHERE t.sale_id=s.sale_id) FROM ospos_sales s WHERE sale_id={i}")[0]

print("1. VAT on one item")
best = None
for b, p, c in s.sql("SELECT item_number,ROUND(unit_price*100),ROUND(cost_price*100) FROM ospos_items WHERE taxable=1 AND unit_price<60 ORDER BY item_id"):
    for q in range(2, 7):
        t = int(float(p)) * q
        if t % 111 == 5 and best is None: best = (b, t, q)
b, t, q = best; print("  item", b, "pieces", q, "total", t / 100, "exact VAT", round(t * 11 / 11100, 5), "saved (sale, LL, dollars, VAT)", show(sale([(b, q, 0)])))

print("2. Refund after the wholesale price changed")
b, c, i = s.sql("SELECT item_number,cost_price,item_id FROM ospos_items WHERE cost_price BETWEEN 5 AND 5.5 AND taxable=1 LIMIT 1")[0]
n = sale([(b, 2, 0)]); import run; run.shop = s; f = run.fields(A.get(f"/items/view/{i}", ajax=True)); new = round(float(c) * 90 * 1.2) * 1000
f = [(k, str(new) if k == "cost_price" else v) for k, v in f if not re.match(r"boxes\[|offers\[|extra_barcodes_", k)]; print("  saved:", json.loads(A.post(f"/items/save/{i}", f, ajax=True))["success"])
C.post("/sales/changeMode", {"mode": "return"}); h = C.post("/sales/add", {"item": f"POS {n}"}); m = pay(h); C.post("/sales/changeMode", {"mode": "sale"})
print("  sale, return (sale, pieces, cost each):", s.sql(f"SELECT sale_id,quantity_purchased,item_cost_price,item_unit_price FROM ospos_sales_items WHERE sale_id IN ({n},{m})"))

print("3. Delivery of one item at the price the page suggests")
b, c = s.sql("SELECT item_number,cost_price FROM ospos_items WHERE cost_price BETWEEN 10 AND 12 AND taxable=1 LIMIT 1")[0]
K.post("/receivings/cancelReceiving"); K.post("/receivings/setSupplier", {"supplier_id": 31}); K.post("/receivings/add", {"item": b}); h = K.post("/receivings/complete", {"payment_type": "Cash", "amount_tendered": ""}); r = int(re.search(r"RECV (\d+)", h)[1])
print("  wholesale price with VAT", c, "paid", s.sql(f"SELECT item_unit_price,vat_amount,(SELECT lbp_total FROM ospos_receivings WHERE receiving_id={r}) FROM ospos_receivings_items WHERE receiving_id={r}"))

print("4. Item without a merchant in the merchants report")
u = "2026-11-02/2026-11-02/complete/all"; h = A.get(f"/reports/summary_suppliers/{u}"); rows = json.loads(re.search(r"\bdata: (\[.*?\])(?:,\s*\n|\n)", h, re.S)[1]); i = h.find('id="report_summary"'); print("  rows:", [(x["supplier_name"], x["total"]) for x in rows], "| bottom:", plain(h[i:i + 1500])[:120])
