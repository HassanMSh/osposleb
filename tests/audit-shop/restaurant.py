"""A short day on the restaurant version: settings page, a sale with add-ons and discounts, a receipt with its kitchen ticket, a return by receipt, a held sale, a delivery, the day's reports. 
Usage: python3 restaurant.py [DAY]     use a day without other sales"""
import json, re, sys
from lib import *
import run
from snapshot import clean
day = sys.argv[1] if len(sys.argv) > 1 else "2026-12-05"; s = Shop(); s.set_clock(at(day + " 10:00:00")); A = Session(s, "admin").login(); C = Session(s, "cashier1").login(); K = Session(s, "keeper").login(); bad = 0
def ok(what, got, want):
    """Prints one check."""
    global bad; bad += got != want; print("PASS" if got == want else "FAIL", what, got if got == want else f"got {got}, expected {want}")
head = open(f"{HERE}/data/items.csv", encoding="utf-8-sig").readline().strip()
rows = [("RBURGER", "برغر", "Food", "5.55", "11.10", "default", ""), ("RCOLA", "كولا", "Food", "1.11", "2.22", "default", ""), ("RONION", "بلا بصل", "Add-ons", "0.00", "0.00", "no vat", "exempt"), ("RCHEESE", "جبنة إضافية", "Add-ons", "0.50", "1.00", "no vat", "exempt")]
if not s.one("SELECT 1 FROM ospos_items WHERE item_number='RBURGER'"): print("import", A.raw("POST", "/items/importCsvFile", {}, files={"file_path": ("r.csv", ("\ufeff" + head + "\n" + "".join(f",{b},{n},{c},,{w},{p},,,,,0,,,,,,stock,{t},{x},50\n" for b, n, c, w, p, t, x in rows)).encode())}, ajax=True)[2][:120])
def layout(v):
    """Chooses the till layout on the Settings page."""
    f = re.search(r'<form[^>]*id="general_config_form".*?</form>', A.get("/config"), re.S)[0]; d = [(k, {"till_layout": v, "till_addon_category": "Add-ons"}.get(k, x)) for k, x in run.fields(f.replace("general_config_form", "item_form"))]
    r = A.json("/config/saveGeneral", d); return r["success"], s.one("SELECT value FROM ospos_app_config WHERE `key`='till_layout'")
ok("restaurant layout saved", layout("restaurant"), (True, "restaurant")); ids = {r[1]: r[0] for r in s.sql("SELECT item_id,item_number FROM ospos_items WHERE item_number LIKE 'R%'")}
C.post("/sales/cancel"); C.post("/sales/changeMode", {"mode": "sale"}); h = C.get("/sales"); ok("menu shows the food", all(n in h for _, n, *_ in rows), True)
def order(codes):
    """Taps the items, the way the menu buttons send them."""
    for c in codes: h = run.check(C.post("/sales/add", {"item": ids[c]}), c)
    return h
def pay(h):
    """Completes with cash. Returns the receipt number, the amount and the page."""
    a = run.due(h); p = C.post("/sales/addPaymentAndComplete", {"amount_tendered": a}); m = re.search(r'id="sale_id">[^<]*?(\d+)\s*</div>', p)
    if not m: sys.exit("FAIL no receipt: " + run.text(p)[:300])
    return int(m[1]), a, p
db = lambda i: (lambda r: [f"{float(r[0]):.2f}", f"{float(r[1]):.2f}", str(round(float(r[2])))])(s.sql(f"SELECT (SELECT SUM(payment_amount-cash_refund) FROM ospos_sales_payments WHERE sale_id={i}),(SELECT IFNULL(SUM(sale_tax_amount),0) FROM ospos_sales_taxes WHERE sale_id={i}),lbp_total FROM ospos_sales WHERE sale_id={i}")[0])
# 11.10 + 0 + 1.00 + 11.10 + 2.22 = 25.42; VAT = 24.42 x 11/111 = 2.42; 2,287,800 LL is shown to 1,000: 2,288,000
i, a, p = pay(order(["RBURGER", "RONION", "RCHEESE", "RBURGER", "RCOLA"])); ok("sale with add-ons: paid, VAT, LL", db(i), ["25.42", "2.42", "2288000"]); t = re.search(r'class="[^"]*kitchen-ticket.*', p, re.S); ok("kitchen ticket printed, without prices", bool(t) and "برغر" in t[0] and "25.42" not in run.text(t[0])[:400], True)
ok("lines kept in order", [r[0] for r in s.sql(f"SELECT item_number FROM ospos_sales_items JOIN ospos_items USING(item_id) WHERE sale_id={i} ORDER BY line")], ["RBURGER", "RONION", "RCHEESE", "RBURGER", "RCOLA"])
# burger less 10% = 9.99, cola 2.22: 12.21, VAT 1.21, 1,098,900 -> 1,099,000 LL
h = order(["RBURGER", "RCOLA"]); q = re.search(r'<input[^>]*name="price"[^>]*form="cart_1"[^>]*>', h); price = re.search(r'value="([^"]*)"', q[0])[1] if q else "0"; h = run.check(C.post("/sales/editItem/1", {"quantity": 1, "discount": 10, "discount_type": 0, "location": 1, "description": "", "serialnumber": "", "price": price}), "discount"); j, a, p = pay(h); ok("sale with a 10% line discount", db(j), ["12.21", "1.21", "1099000"])
order(["RCOLA"]); C.post("/sales/suspend"); held = s.one("SELECT MAX(sale_id) FROM ospos_sales WHERE sale_status=1"); k, a, p = pay(run.check(C.post("/sales/unsuspend", {"suspended_sale_id": held}), "resume")); ok("held sale resumed", db(k)[0], "2.22")
C.post("/sales/changeMode", {"mode": "return"}); h = run.check(C.post("/sales/add", {"item": f"POS {j}"}), "receipt"); r, a, p = pay(h); C.post("/sales/changeMode", {"mode": "sale"}); ok("return by receipt gives the paid price back", db(r), ["-12.21", "-1.21", "-1099000"]); ok("no kitchen ticket for a return", 'kitchen-ticket"' in p, False)
new = bool(s.sql("SHOW COLUMNS FROM ospos_receivings_items LIKE 'price_includes_vat'")); inside = new and s.one("SELECT value FROM ospos_app_config WHERE `key`='receiving_cost_includes_vat'") == "1"
K.post("/receivings/cancelReceiving"); K.post("/receivings/changeMode", {"mode": "receive"}); K.post("/receivings/changeCurrency", {"currency": "USD"}); K.post("/receivings/setSupplier", {"supplier_id": 31}); K.post("/receivings/add", {"item": "RBURGER"})
run.check(K.post("/receivings/editItem/1", {"item_id": ids["RBURGER"], "price": "5.55", "quantity": 20, "free_quantity": 0, "discount": 0, "discount_type": 0, "receiving_quantity": 1, "description": "", "serialnumber": "", "pack_unit": "", "price_unit": "piece", "currency": "USD"}), "line"); m = re.search(r"RECV (\d+)", K.post("/receivings/complete", {"payment_type": "Cash", "amount_tendered": ""}))[1]
ok("delivery of 20 at 5.55: VAT, LL", s.sql(f"SELECT vat_amount,lbp_total FROM ospos_receivings_items JOIN ospos_receivings USING(receiving_id) WHERE receiving_id={m}")[0], ["11.00", "9990000"] if inside else ["12.21", "11088900" if not new else "11089000"])
f = A.json_get(f"/sales/periodFigures?period=range&start_date={day}&end_date={day}"); print("day figures", json.dumps({k: f[k] for k in ("sold", "sales_count", "returns_count", "bought", "net", "item_profit")}, ensure_ascii=False)); ok("sold on the day", f["sold"]["store"], "$27.64"); ok("bought on the day", f["bought"], "$111.00" if inside else "$123.21")
u = f"{day}/{day}"
for q in ("summary_sales", "summary_items", "summary_categories", "summary_suppliers", "summary_taxes", "detailed_sales"):
    if q == "detailed_sales":
        total = A.json_get(f"/reports/{q}/{u}/complete/all?part=totals")["html"]
        ok(q, "27.64" in clean(total), True)
    else:
        st, _, h = A.raw("GET", f"/reports/{q}/{u}/complete/all"); ok(q, (st, "27.64" in clean(h)), (200, True))
ok("back to the shop layout", layout("shop"), (True, "shop")); h = C.get("/sales"); ok("scan box is back", 'name="item"' in h, True); print("wrong:", bad); sys.exit(bad > 0)
