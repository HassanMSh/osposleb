"""One delivery of 100 different items (issue #541), half of them boxes when they exist, at the suggested wholesale prices.
Usage: python3 hundred.py [COUNT]     exit 1 when it is lost or its total is wrong."""
import re, sys
from lib import *
from ledger import hu
import run
n = int(sys.argv[1]) if len(sys.argv) > 1 else 100; s = Shop(); run.load_ids(); K = Session(s, "keeper").login(); K.post("/receivings/cancelReceiving"); K.post("/receivings/changeMode", {"mode": "receive"})
box = [i["packs"][0]["code"] for i in run.items if i["packs"] and i["packs"][0]["kind"] != "offer"][:n // 2]; one = [i["barcode"] for i in run.items if not i["packs"]][:n - len(box)]
for k, c in enumerate(box + one, 1):
    try: run.check(K.post("/receivings/add", {"item": c}), "add")
    except Exception as x: sys.exit(f"LOST at line {k}: {str(x)[:80]}")
size = s.one("SELECT MAX(LENGTH(data)) FROM ospos_sessions"); h = K.post("/receivings/complete", {"payment_type": "Cash", "amount_tendered": ""}); m = re.search(r"RECV (\d+)", h)
if not m: sys.exit("LOST at Finish")
# VAT worked out from the wholesale prices of the items: inside them when the setting is on, on top when it is off.
inside = s.one("SELECT value FROM ospos_app_config WHERE `key`='receiving_cost_includes_vat'") == "1"; price = {c: round(float(p) * 100) if v == "1" else 0 for c, p, v in s.sql("SELECT item_number,cost_price,taxable FROM ospos_items UNION ALL SELECT offer_number,box_cost,taxable FROM ospos_item_offers o JOIN ospos_items i USING(item_id) WHERE o.deleted=0 AND box_cost IS NOT NULL")}
want = sum(hu(price[c] * 11, 111 if inside else 100) for c in box + one)
r = s.sql(f"SELECT COUNT(DISTINCT item_id),SUM(vat_amount),MAX(lbp_total) FROM ospos_receivings_items JOIN ospos_receivings USING(receiving_id) WHERE receiving_id={m[1]}")[0]
good = int(r[0]) == n and round(float(r[1]) * 100) == want; print(f"delivery of {n}: RECV {m[1]}, items saved {r[0]}, VAT {r[1]} (worked out {want / 100:.2f}), LL {r[2]}, page data {size} bytes", "PASS" if good else "FAIL"); sys.exit(not good)
