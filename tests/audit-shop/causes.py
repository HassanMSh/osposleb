"""Explains the differences found by compare1.py and gives the month's cost of each cause, plus the month in numbers.
Usage: python3 causes.py [main|clean]     writes results/<name>-causes.json"""
import json, sys
from collections import defaultdict
from lib import HERE, shop_name
from ledger import RATE, books, hu, k1000
name = shop_name(sys.argv); B = books(name); D = json.load(open(f"{HERE}/results/{name}-differences.json", encoding="utf8")); S = list(B["sales"].values()); by = {s["key"]: s for s in S}; O = {}
key = lambda d: d["key"].split()[0]

# 1. VAT one cent too high: the price before VAT is cut at 4 decimals on every line
app_vat = lambda s: hu(sum(t * 100 - t * 10000 // 111 for t in [abs(x["net"] - x["share"]) for x in s["lines"] if x["rate"]]), 100)
v = [d for k in ("sale: VAT", "return: VAT") for d in D.get(k, [])]; ok = [d for d in v if abs(d["shop"]) // 1000 == app_vat(by[key(d)])]
O["vat_cut"] = dict(count=len(v), explained=len(ok), net_cents=sum(d["gap"] for d in v) // 1000, examples=[d["key"] for d in v[:3]], other=[d for d in v if d not in ok][:5])
# 2. LL price of a discounted piece taken from the line total in cents
app_ll = lambda x: k1000(x["net"] * RATE, 100 * x["qty"]) * x["qty"]
def sale_ll(s):
    """The LL total when each unit price is taken from the line total in cents."""
    t = sum(app_ll(x) for x in s["lines"]); return t - k1000(t * s["D"], 1000)
p = [d for k in ("sale: pounds", "return: pounds") for d in D.get(k, [])]; ok = [d for d in p if sale_ll(by[key(d)]) == d["shop"]]
O["ll_unit"] = dict(count=len(p), explained=len(ok), net_ll=sum(d["gap"] for d in p), abs_ll=sum(abs(d["gap"]) for d in p), largest=max((abs(d["gap"]) for d in p), default=0), examples=[(d["key"], d["books"], d["shop"]) for d in p[:3]], other=[d for d in p if d not in ok][:5])
# 3. Cost on returns taken from today's wholesale price
c = D.get("return: cost of goods", []); O["return_cost"] = dict(count=len(c), returns=sum(s["ret"] for s in S), net_cents=sum(d["gap"] for d in c) // 1000, abs_cents=sum(abs(d["gap"]) for d in c) // 1000, examples=[(d["key"], d["books"] // 1000, d["shop"] // 1000, "of " + str(by[key(d)].get("of"))) for d in sorted(c, key=lambda d: -abs(d["gap"]))[:3]])
O["sale_cost"] = len(D.get("sale: cost of goods", []))
# 4. #453: LL total of the month against dollars x 90,000
for w, xs in (("sales", [s for s in S if not s["ret"]]), ("returns", [s for s in S if s["ret"]])):
    gap = [s["ll"] - s["usd"] * RATE // 100 for s in xs]; O["453_" + w] = dict(net_ll=sum(gap), up=sum(g for g in gap if g > 0), down=sum(g for g in gap if g < 0), largest=max(map(abs, gap)))
# 5. Deliveries
for cur in ("USD", "LBP"):
    for k in ("dollars before VAT", "VAT", "pounds"):
        d = [x for t in ("delivery", "return to merchant") for x in D.get(f"{t} {cur}: {k}", [])]; O[f"delivery_{cur}_{k}"] = dict(count=len(d), net=sum(x["gap"] for x in d) // (1 if k == "pounds" else 1000), examples=[(x["key"], x["books"], x["shop"]) for x in d[:2]])
# 6. The suggested price in Receivings already has VAT in it
O["vat_twice"] = dict(vat_cents=sum(d["vat"] for d in B["deliveries"].values()), if_not_corrected_cents=sum(hu(max(0, x["pieces"] - x["free"]) * B["cost"][x["i"]] * 11, 100) for d in B["deliveries"].values() if d["type"] == "receive" for x in d["lines"] if x["vat"]))
# 7. Profit before VAT, and what it would be if the cost kept its VAT (as before #523)
ex = sum(s["usd"] - s["vat"] for s in S); cogs = sum(s["cogs"] for s in S); inside = sum(hu(x["cogs"] * 11, 111) for s in S for x in s["lines"] if x["rate"]); O["profit"] = dict(sales_ex_vat=ex, cost_with_vat=cogs, vat_in_cost=inside, cost_kept_vat=ex - cogs, books=ex - cogs + inside, with_vat=sum(s["usd"] for s in S) - cogs)
# 8. Returns of one sale in parts
parts = defaultdict(list); [parts[s["of"]].append(s) for s in S if s.get("of")]; orig = {s["sale_id"]: s for s in S}; f = []
for i, r in parts.items():
    if len(r) > 1 and sum(-x["pieces"] for y in r for x in y["lines"]) == sum(x["pieces"] for x in orig[i]["lines"]): f.append((i, orig[i]["usd"] + sum(y["usd"] for y in r), orig[i]["ll"] + sum(y["ll"] for y in r)))
O["478"] = dict(fully_returned_in_parts=len(f), differ=[x for x in f if x[1] or x[2]][:6])
dl = B["deliveries"].values(); ex_ = B["expenses"].values(); m = lambda g: sum(g)
O["month"] = dict(sales=m(not s["ret"] for s in S), returns=m(s["ret"] for s in S), items_sold=m(x["pieces"] for s in S if not s["ret"] for x in s["lines"]), gross=m(s["usd"] for s in S if not s["ret"]), refunds=m(s["usd"] for s in S if s["ret"]), net=m(s["usd"] for s in S), ll=m(s["ll"] for s in S), vat=m(s["vat"] for s in S), line_off=m(s["line_off"] for s in S if not s["ret"]), sale_off=m(s["pool"] for s in S if not s["ret"]), cogs=cogs,
    bought=hu(m(d["total"] for d in dl), 1000), bought_ll=m(d["ll"] for d in dl), vat_paid=m(d["vat"] for d in dl), deliveries=len(dl), merchant_off=hu(m(d["off"] for d in dl), 1000), free=m(d["free_value"] for d in dl if d["cur"]), expenses=m(e["usd"] for e in ex_), opening=B["opening"], closing=B["closing"], revalued=B["revalued"], pieces=m(B["stock"]),
    received_value=m(d["list_value"] for d in dl), cash_usd=m(s["cash"][0] for s in S), cash_ll=m(s["cash"][1] for s in S), cash_deliveries=hu(m(d["total"] for d in dl if d["pay"] == "Cash"), 1000), cash_expenses=m(e["usd"] for e in ex_ if e["pay"] == "Cash"))
json.dump(O, open(f"{HERE}/results/{name}-causes.json", "w", encoding="utf8"), ensure_ascii=False, indent=1)
for k, v in O.items(): print(k, json.dumps(v, ensure_ascii=False)[:520])
