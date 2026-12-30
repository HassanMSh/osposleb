"""Compares the item list, every sale, every delivery, every expense and the stock in the shop with the books. Usage: python3 compare1.py [main|clean] [--import]
Writes results/<name>-differences.json and prints one line per kind of difference."""
import json, sys
from collections import defaultdict
from lib import HERE, Shop, shop_name
from ledger import books, hu, k1000, RATE
name = shop_name(sys.argv); shop = Shop(name)
D = defaultdict(list)
def cents(t):
    """An amount from the database in thousandths of a cent."""
    n = t.lstrip("-"); w, _, f = n.partition("."); v = int(w or 0) * 100000 + int((f + "00000")[:5]); return (-1 if t[0] == "-" else 1) * v   # thousandths of a cent
def diff(kind, key, want, got, **more):
    """Notes a difference between the books and the shop."""
    if want != got: D[kind].append(dict(key=key, books=want, shop=got, gap=(got - want) if isinstance(want, int) and isinstance(got, int) else None, **more))

def check_import():
    """Compares the items in the shop with the CSV file, field by field."""
    items = json.load(open(f"{HERE}/data/items.json", encoding="utf8"))
    rows = {r[0]: r[1:] for r in shop.sql("SELECT i.item_number,i.name,i.category,i.cost_price,i.unit_price,i.taxable,IFNULL(i.supplier_id,0),i.reorder_level,q.quantity,(SELECT COUNT(*) FROM ospos_items_taxes t WHERE t.item_id=i.item_id),i.deleted FROM ospos_items i JOIN ospos_item_quantities q USING(item_id)")}
    diff("import: number of items", "-", len(items), len(rows))
    for it in items:
        r = rows.get(it["barcode"])
        if not r: D["import: barcode missing"].append(dict(key=it["barcode"])); continue
        for f, w, g in (("name", it["name"], r[0]), ("category", it["category"], r[1]), ("cost", it["cost"] * 1000, cents(r[2])), ("price", it["price"] * 1000, cents(r[3])), ("VAT", 0 if it["exempt"] else 1, int(r[4])), ("supplier", it["merchant"], int(r[5])), ("reorder", it["reorder"], int(float(r[6]))), ("stock", it["stock"], int(float(r[7]))), ("own rate rows", 0, int(r[8]))): diff("import: " + f, it["barcode"], w, g)

def check_month():
    """Compares every sale, return, delivery, expense and item with the books."""
    B = books(name); ids = {}
    items = json.load(open(f"{HERE}/data/items.json", encoding="utf8")); num = {r[0]: r[1] for r in shop.sql("SELECT item_id,item_number FROM ospos_items")}
    head = {int(r[0]): r for r in shop.sql("SELECT s.sale_id,s.sale_time,s.sale_type,IFNULL(s.lbp_total,'0'),IFNULL((SELECT SUM(payment_amount-cash_refund) FROM ospos_sales_payments p WHERE p.sale_id=s.sale_id),0),IFNULL((SELECT SUM(sale_tax_amount) FROM ospos_sales_taxes t WHERE t.sale_id=s.sale_id),0),e.username FROM ospos_sales s JOIN ospos_employees e ON e.person_id=s.employee_id WHERE s.sale_status=0")}
    lines = defaultdict(list)
    for r in shop.sql("SELECT sale_id,line,item_id,quantity_purchased,item_cost_price,sale_discount_share,item_unit_price,discount,IFNULL(offer_quantity,0) FROM ospos_sales_items ORDER BY sale_id,line"): lines[int(r[0])].append(r)
    for s in B["sales"].values():
        h = head.pop(s["sale_id"], None); k = f"{s['key']} (POS {s['sale_id']})"
        if not h: D["sale missing in the shop"].append(dict(key=k)); continue
        w = "return" if s["ret"] else "sale"; L = lines[s["sale_id"]]; more = dict(sale=s["sale_id"], day=s["day"], D=s["D"], n=len(s["lines"]))
        diff(f"{w}: dollars", k, s["usd"] * 1000, cents(h[4]), **more); diff(f"{w}: pounds", k, s["ll"], int(float(h[3])), **more); diff(f"{w}: VAT", k, s["vat"] * 1000, cents(h[5]), **more)
        diff(f"{w}: cost of goods", k, s["cogs"] * 1000, sum(cents(r[4]) * round(float(r[3])) for r in L), **more); diff(f"{w}: pieces", k, sum(x["pieces"] for x in s["lines"]), round(sum(float(r[3]) for r in L)), **more)
        diff(f"{w}: whole-sale discount", k, s["pool"] * 1000, sum(cents(r[5]) for r in L), **more); diff(f"{w}: day", k, s["day"], h[1][:10]); diff(f"{w}: minute", k, s["at"][:16], h[1][:16]); diff(f"{w}: cashier", k, s["user"], h[6])
    for i in head: D["sale in the shop but not in the books"].append(dict(key=i))
    rec = {int(r[0]): r for r in shop.sql("SELECT r.receiving_id,r.receiving_time,IFNULL(r.lbp_total,0),r.supplier_id,r.currency,r.payment_type,SUM(IFNULL(pack_price,item_unit_price*i.receiving_quantity)*(quantity_purchased-free_quantity)*IF(discount_type=0,1-discount/100,1)-IF(discount_type=1,discount,0)-IF(price_includes_vat=1,vat_amount,0)),IFNULL(GROUP_CONCAT(DISTINCT IF(vat_rate>0,price_includes_vat,NULL) ORDER BY price_includes_vat),''),'-',SUM(vat_amount),SUM(quantity_purchased*i.receiving_quantity) FROM ospos_receivings r JOIN ospos_receivings_items i USING(receiving_id) GROUP BY r.receiving_id")}
    one = defaultdict(list)
    for i, v in shop.sql("SELECT receiving_id,vat_amount FROM ospos_receivings_items"): one[int(i)].append(cents(v) // 1000)
    for d in B["deliveries"].values():
        r = rec.pop(d["id"], None); k = f"{d['key']} (RECV {d['id']})"; w = ("delivery " if d["type"] == "receive" else "return to merchant ") + d["cur"]
        if not r: D["delivery missing in the shop"].append(dict(key=k)); continue
        diff(f"{w}: dollars before VAT", k, d["net"], cents(r[6]), by_260=abs(d["net_c"] - cents(r[6])) <= len(d["lines"])); diff(f"{w}: rule saved with the lines", k, ",".join(d["rules"]), r[7]); diff(f"{w}: VAT", k, d["vat"] * 1000, cents(r[9]), by_260=d["vat_c"] * 1000 == cents(r[9])); diff(f"{w}: VAT of each line", k, sorted(x["vat_c"] for x in d["lines"]), sorted(one[d["id"]])); diff(f"{w}: pounds", k, d["ll"], int(float(r[2])), n=len(d["lines"]), **(dict(by_260=d["ll_k"] == int(float(r[2]))) if d["cur"] == "USD" else {})); diff(f"{w}: pieces", k, sum(x["pieces"] for x in d["lines"]), round(float(r[10])))
        diff(f"{w}: merchant", k, d["merchant"], int(r[3])); diff(f"{w}: day", k, d["day"], r[1][:10]); diff(f"{w}: payment", k, d["pay"], r[5]); diff(f"{w}: currency", k, d["cur"], r[4])
    for i in rec: D["delivery in the shop but not in the books"].append(dict(key=i))
    ex = {r[0]: r for r in shop.sql("SELECT description,amount,DATE(date),payment_type FROM ospos_expenses WHERE deleted=0")}
    for e in B["expenses"].values():
        r = ex.pop(e["key"], None)
        if not r: D["expense missing"].append(dict(key=e["key"])); continue
        diff("expense: amount", e["key"], e["usd"] * 1000, cents(r[1])); diff("expense: day", e["key"], e["day"], r[2]); diff("expense: payment", e["key"], e["pay"], r[3])
    for i in ex: D["expense not in the books"].append(dict(key=i))
    st = {num[r[0]]: r for r in shop.sql("SELECT i.item_id,q.quantity,i.cost_price,i.unit_price,(SELECT SUM(trans_inventory) FROM ospos_inventory v WHERE v.trans_items=i.item_id) FROM ospos_items i JOIN ospos_item_quantities q USING(item_id)")}
    for i, it in enumerate(items):
        r = st[it["barcode"]]; diff("stock: pieces", it["barcode"], B["stock"][i], round(float(r[1]))); diff("stock: movement list adds up", it["barcode"], round(float(r[1])), round(float(r[4]))); diff("item: wholesale price now", it["barcode"], B["cost"][i] * 1000, cents(r[2])); diff("item: price now", it["barcode"], B["price"][i] * 1000, cents(r[3]))
    print(f"compared {len(B['sales'])} sales and returns, {len(B['deliveries'])} deliveries, {len(B['expenses'])} expenses, {len(items)} items")

if __name__ == "__main__":
    check_import() if "--import" in sys.argv else check_month()
    json.dump(D, open(f"{HERE}/results/{name}-differences{'-import' if '--import' in sys.argv else ''}.json", "w", encoding="utf8"), ensure_ascii=False, indent=0)
    for k, v in sorted(D.items()): print(f"{k}: {len(v)} differ" + (f", net {sum(x['gap'] for x in v):,}" if v[0].get("gap") is not None else "") + "; e.g. " + str({a: b for a, b in v[0].items()})[:230])
    n260 = [x for v in D.values() for x in v if "by_260" in x]; print("delivery values that differ:", len(n260), "explained by prices kept in cents (#260) or lines shown to 1,000 LL:", sum(x["by_260"] for x in n260))
    if not D: print("no differences")
