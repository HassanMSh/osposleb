"""CSV import with merchants (#524) and the merchants report with items that have none: 
Usage: python3 merchants.py DAY     use a day without other sales"""
import html, json, re, sys
from lib import *
import run
day = sys.argv[1]; s = Shop(); s.set_clock(at(day + " 10:00:00")); A = Session(s, "admin").login(); C = Session(s, "cashier1").login(); bad = 0
def ok(what, got, want):
    """Prints one check."""
    global bad; bad += got != want; print("PASS" if got == want else "FAIL", what, got if got == want else f"got {got}, expected {want}")
head = open(f"{HERE}/data/items.csv", encoding="utf-8-sig").readline().strip()
def imp(rows):
    """Imports rows of barcode, merchant, cost, price, stock. Returns whether the shop accepted them, and its message."""
    b = "\ufeff" + head + "\n" + "".join(f"{i},{c},صنف {c},تجربة,{m},{w},{p},,,,,0,,,,,,stock,default,,{q}\n" for i, c, m, w, p, q in rows); r = json.loads(A.raw("POST", "/items/importCsvFile", {}, files={"file_path": ("m.csv", b.encode())}, ajax=True)[2]); return r["success"], r["message"]
got = lambda: s.sql("SELECT item_number,IFNULL(supplier_id,'-'),cost_price,unit_price FROM ospos_items WHERE item_number LIKE 'MM%' ORDER BY item_number")
n0 = s.one("SELECT COUNT(*) FROM ospos_items"); r = imp([("", "MM1", 31, "5.55", "11.10", 10), ("", "MM2", 32, "1.11", "3.33", 10), ("", "MM3", "", "2.22", "4.44", 10)]); ok("import with merchants", r[0], True)
ok("merchants saved", got(), [["MM1", "31", "5.55", "11.10"], ["MM2", "32", "1.11", "3.33"], ["MM3", "-", "2.22", "4.44"]]); i1 = s.one("SELECT item_id FROM ospos_items WHERE item_number='MM1'")
r = imp([("", "MM4", 31, "1.00", "2.00", 1), ("", "MM5", 9999, "1.00", "2.00", 1)]); ok("unknown merchant refused", r[0], False); print("   message:", re.sub("<[^>]+>", " ", r[1])[:200]); ok("no row of it saved", len(got()), 3)
r = imp([(i1, "MM1", "", "5.55", "11.10", 0)]); ok("empty merchant cell keeps the merchant", (r[0], got()[0][1]), (True, "31")); r = imp([(i1, "MM1", 33, "5.55", "11.10", 0)]); ok("merchant changed by import", (r[0], got()[0][1]), (True, "33"))
C.post("/sales/cancel"); C.post("/sales/changeMode", {"mode": "sale"})
for c in ("MM1", "MM2", "MM3", "MM3"): h = run.check(C.post("/sales/add", {"item": c}), c)
i, a = run.finish(C, h); ok("sale of 11.10 + 3.33 + 2 x 4.44", a, "23.31")
h = A.get(f"/reports/summary_suppliers/{day}/{day}/complete/all"); rows = json.loads(re.search(r"\bdata: (\[.*?\])(?:,\s*\n|\n)", h, re.S)[1]); print("   rows:", [{k: v for k, v in x.items() if k in ("supplier_name", "supplier", "total", "tax", "cost", "profit")} for x in rows])
m = lambda x: round(float(re.sub(r"[^\d.-]", "", x)) * 100); ok("rows add up to the sale", (len(rows), sum(m(x["total"]) for x in rows), sum(m(x["profit"]) for x in rows)), (3, 2331, 2331 - 231 - 1000))   # cost before VAT 5.00 + 1.00 + 4.00
ok("last row is the items without a merchant", m(rows[-1]["total"]), 888); print("wrong:", bad); sys.exit(bad > 0)
