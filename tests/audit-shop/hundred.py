"""One delivery of 100 different items (issue #541), half of them boxes when they exist: 
Usage: python3 hundred.py [COUNT]     exit 1 when it is lost or its total is wrong."""
import re, sys
from lib import *
import run
n = int(sys.argv[1]) if len(sys.argv) > 1 else 100; s = Shop(); run.load_ids(); K = Session(s, "keeper").login(); K.post("/receivings/cancelReceiving"); K.post("/receivings/changeMode", {"mode": "receive"})
box = [i["packs"][0]["code"] for i in run.items if i["packs"] and i["packs"][0]["kind"] != "offer"][:n // 2]; one = [i["barcode"] for i in run.items if not i["packs"]][:n - len(box)]
for k, c in enumerate(box + one, 1):
    try: run.check(K.post("/receivings/add", {"item": c}), "add")
    except Exception as x: sys.exit(f"LOST at line {k}: {str(x)[:80]}")
size = s.one("SELECT MAX(LENGTH(data)) FROM ospos_sessions"); h = K.post("/receivings/complete", {"payment_type": "Cash", "amount_tendered": ""}); m = re.search(r"RECV (\d+)", h)
if not m: sys.exit("LOST at Finish")
r = s.sql(f"SELECT COUNT(DISTINCT item_id),SUM(vat_amount),MAX(lbp_total) FROM ospos_receivings_items JOIN ospos_receivings USING(receiving_id) WHERE receiving_id={m[1]}")[0]
print(f"delivery of {n}: RECV {m[1]}, items saved {r[0]}, VAT {r[1]}, LL {r[2]}, page data {size} bytes", "OK" if int(r[0]) == n else "WRONG"); sys.exit(int(r[0]) != n)
