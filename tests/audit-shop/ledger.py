"""The accountant's own books. Whole numbers only: dollars in cents, pounds in LL. It never reads the shop or its code.
It reads what was planned (items, plan) and which events really happened (journal).

Rules and where each one comes from:
 R1 A price typed in LL is kept as dollars with two decimals, half a cent goes up (issue #137, operations-runbook.md).
 R2 The pound price of one piece or pack, after its discount, is rounded to 1,000 LL (500 goes up), then multiplied by the quantity (#137, runbook).
 R3 A line discount is a percent of the line and is rounded to the cent per line (#286: "The till rounds the discount of each line").
 R4 A whole-sale percent comes off the dollar total, rounded to the cent, and off the pound total, rounded to 1,000 LL (#270, #453, shop-discounts.md).
    It is shared over the lines by value and the shares add up exactly (#251). Which line takes the last cent is NOT written down: largest remainder is used here.
 R5 Tax is included: VAT = amount x 11 / 111, worked out after discounts, rounded once per sale and rate (owner's decision in #355).
 R6 A box without its own price costs the rounded piece price times its pieces (item-offers.md).
 R7b Boxes returned one at a time give back equal whole-cent shares, the last box takes the remainder (item-offers.md).
 R7 A return with the receipt gives back the price, discount and share of the whole-sale discount of that sale (returns.md). The last part gives back what is left of the amount paid (owner, 2026-12-29, #478). The pounds of an earlier part follow its rounded dollars: $2.55 is 230,000 LL (owner's example in #478). The rounding of a middle part is NOT written down: half a cent goes up here.
 R8 The cost of goods sold is the wholesale price on the day of the sale (shop-receivings.md: "Each sale keeps the wholesale and retail price it was sold at").
    A return takes back the cost that was booked with its sale (accounting rule; the app's documents do not say).
 R12 A wholesale price has VAT in it when the item has VAT. Owner, 2026-12-29 (#523): "The client will enter the wholesale price vat included by the merchant, then adds the sale price vat precalculated/included".
    Real profit before VAT therefore takes 11/111 out of the cost (causes.py, "profit").
 R9 A delivery is paid for (quantity - free) units, less the line discount. The typed price and the discount have VAT in them (R12), so VAT = amount x 11 / 111, rounded per line.
    A delivery saved before the setting was ticked (VAT_IN_FROM) had 11% VAT added on top (#246), and keeps it, also when it is returned by its number later (#523).
 R10 A delivery typed in LL is owed in LL; its dollar value is that LL amount / 90,000. The app works from prices kept in cents (#260).
 R11 Drawer = cash sales - cash deliveries - cash expenses. External payments do not touch it (runbook, #485).
"""
import json, sys
from collections import defaultdict
from lib import CONF, HERE

RATE = 90000
def hu(n, d):
    """n / d to a whole number, halves away from zero."""
    s = -1 if (n < 0) != (d < 0) else 1; n, d = abs(n), abs(d); return s * ((2 * n + d) // (2 * d))
def k1000(n, d=1):
    """n / d rounded to 1,000 LL."""
    return hu(n, d * 1000) * 1000
def to_cents(ll):
    """Pounds as cents."""
    return hu(ll * 100, RATE)
def tenth(p):
    """A percent in tenths."""
    return round(p * 10)

def before_vat(x):
    """The cost of a sold line without its VAT, in 111ths of a cent, so that nothing is rounded before the end (R12)."""
    return x["cogs"] * (100 if x["rate"] else 111)

def value(x):
    """Adds the amounts of a line: before and after its discount, pounds, pieces and cost (R2, R3, R8)."""
    x["gross"] = x["qty"] * x["unit"]; x["off"] = hu(x["gross"] * x["d"], 1000); x["net"] = x["gross"] - x["off"]
    x["ll"] = k1000(x["unit"] * RATE * (1000 - x["d"]), 100 * 1000) * x["qty"]; x["pieces"] = x["qty"] * x["size"]; x["cogs"] = x["pieces"] * x["cost"]
    return x
def close(xs, D):
    """Adds up the lines of a sale or return and takes the whole-sale discount off (R4, R5)."""
    total = sum(x["net"] for x in xs); ll = sum(x["ll"] for x in xs); pool = sum(x["share"] for x in xs)
    vat = hu(sum(x["net"] - x["share"] for x in xs if x["rate"]) * 11, 111); less = k1000(ll * D, 1000)
    return dict(lines=xs, D=D, usd=total - pool, ll=ll - less, vat=vat, pool=pool, line_off=sum(x["off"] for x in xs), cogs=sum(x["cogs"] for x in xs))
def give_back(src, take):
    """Books a return of [line, quantity] pairs of a sale. A finished line, and a finished receipt, gives back what is left of it (R7)."""
    xs = []
    for k, q in take:
        o = src["lines"][k]; left = o.setdefault("left", {f: o[f] for f in ("qty", "net", "ll", "share")}); x = value(dict({f: o[f] for f in ("i", "kind", "size", "unit", "d", "rate", "cost")}, qty=-q))
        part = dict(qty=q, net=-x["net"], ll=k1000(-x["net"] * RATE, 100 * q) * q, share=o["share"] // o["qty"] * q if o["kind"] != "piece" else hu(o["share"] * q, o["qty"]))
        part = dict(left) if q == left["qty"] else {f: min(part[f], left[f]) for f in part}
        for f in part: left[f] -= part[f]
        x.update(net=-part["net"], off=x["gross"] + part["net"], ll=-part["ll"], share=-part["share"]); xs.append(x)
    s = close(xs, src["D"]); back = src.setdefault("back", dict(ll=0, vat=0)); goods = [o for o in src["lines"] if o["kind"] != "offer"]   # offers cannot be returned
    if all(o.get("left", o)["qty"] == 0 for o in goods): whole = close(goods, src["D"]); s.update({f: back[f] - whole[f] for f in back})
    for f in back: back[f] -= s[f]
    return s

def books(name="main"):
    """Keeps the books of everything the journal says really happened."""
    items = json.load(open(f"{HERE}/data/items.json", encoding="utf8")); plan = json.load(open(f"{HERE}/data/plan.json", encoding="utf8"))
    done = {}
    for l in open(f"{HERE}/data/journal-{name}.jsonl", encoding="utf8"): j = json.loads(l); done[(j["key"], j["type"])] = j
    price = [i["price"] for i in items]; cost = [i["cost"] for i in items]; stock = [i["stock"] for i in items]
    B = dict(sales={}, deliveries={}, expenses={}, opening=sum(s * c for s, c in zip(stock, cost)), revalued=0)
    held = {}

    def line(l, sign=1):
        it = items[l["i"]]; p = it["packs"][l["pack"]] if l["pack"] is not None else None
        unit = price[l["i"]] if not p else to_cents(p["price_ll"]) if p["price_ll"] else to_cents(k1000(price[l["i"]] * RATE, 100) * p["qty"])
        return dict(i=l["i"], kind=p["kind"] if p else "piece", size=p["qty"] if p else 1, unit=unit, d=tenth(l["disc"]), rate=0 if it["exempt"] else 11, cost=cost[l["i"]], qty=l["qty"] * sign)

    def sell(ls, D):
        xs = [value(line(l)) for l in ls]; total = sum(x["net"] for x in xs); pool = hu(total * D, 1000)
        for x in xs: x["share"] = pool * x["net"] // total if total else 0; x["rest"] = pool * x["net"] % total if total else 0
        for x in sorted(xs, key=lambda x: -x["rest"])[:pool - sum(x["share"] for x in xs)]: x["share"] += 1
        return close(xs, D)

    for day in plan:
        for e in day:
            j = done.get((e["key"], e["type"]))
            if not j: continue
            t = e["type"]; d = e["at"][:10]
            if t == "reprice":
                i = e["i"]
                if e["price_ll"] and e["price_ll"] != k1000(price[i] * RATE, 100): price[i] = to_cents(e["price_ll"])
                if e["cost_ll"] and e["cost_ll"] != k1000(cost[i] * RATE, 100): c = to_cents(e["cost_ll"]); B["revalued"] += stock[i] * (c - cost[i]); cost[i] = c
            elif t == "hold": held[e["key"]] = sell(e["lines"], tenth(e["disc"]))
            elif t in ("sale", "resume", "loose", "return"):
                if t == "sale": s = sell(e["lines"], tenth(e["disc"]))
                elif t == "resume": s = held.pop(e["key"])
                elif t == "loose": xs = [value(line(l, -1)) for l in e["lines"]]; [x.update(share=0) for x in xs]; s = close(xs, 0)
                else:
                    src = B["sales"][e["of"]]; s = give_back(src, e["take"]); s["of"] = src["sale_id"]
                for x in s["lines"]: stock[x["i"]] -= x["pieces"]
                s.update(key=e["key"], type=t, sale_id=j["sale_id"], day=d, at=e["at"], user=e["user"], ret=t in ("loose", "return"), tender=e["tender"]); B["sales"][e["key"]] = s
            elif t in ("receive", "mreturn", "mreturn_full"):
                sg = 1 if t == "receive" else -1; inside = (B["deliveries"][e["of"]]["inside"] if t == "mreturn_full" else d >= CONF["VAT_IN_FROM"]); usd, ll, vat_ll, vat, out = 0, 0, 0, 0, []
                for l in e["lines"]:
                    now = inside or (CONF["CORRECTED"] == "1" and items[l["i"]]["barcode"] not in CONF["EXEMPT_LATER"].split(","))
                    it = items[l["i"]]; size = it["packs"][l["pack"]]["qty"] if l["pack"] is not None else 1; paid = l["qty"] - l["free"]; r = 0 if it["exempt"] else 11
                    pc = l["price"] if e["cur"] == "USD" else to_cents(l["price"]); g = paid * pc * 1000   # thousandths of a cent
                    off = hu(g * round(l["dv"] * 100), 10000) if l["dt"] == "pct" else (l["dv"] if e["cur"] == "USD" else to_cents(l["dv"])) * 1000
                    net = g - off; v = hu(net * r, 100 * 1000)
                    if e["cur"] == "LBP": gl = paid * l["price"]; ol = hu(gl * round(l["dv"] * 100), 10000) if l["dt"] == "pct" else l["dv"]; nl = gl - ol; vl = hu(nl * r, 100); net = hu(nl * 100 * 1000, RATE); v = hu(vl * 100, RATE)
                    else: ol = None; nl = hu(net * RATE, 100 * 1000); vl = hu(nl * r, 100)
                    if now:   # everything above is the amount with VAT; take the VAT out
                        if e["cur"] == "LBP": vl = hu(nl * r, 100 + r); v = hu(nl * 100 * r, RATE * (100 + r)); whole = hu(nl * 100 * 1000, RATE); nl -= vl
                        else: whole = g - off; v = hu(whole * r, 1000 * (100 + r)); nl = hu(whole * RATE, 100 * 1000); vl = 0
                        net = whole - v * 1000
                    gc = g - off; vc = hu(gc * r, 1000 * (100 + r)) if now else hu(gc * r, 100 * 1000)   # the same line worked out from prices kept in cents (#260)
                    x = dict(i=l["i"], pieces=sg * l["qty"] * size, free=sg * l["free"] * size, net=sg * net, vat=sg * v, ll=sg * (nl + vl), vat_ll=sg * vl, now=now, rate=r, ll_k=sg * k1000((net + v * 1000) * RATE, 100 * 1000), off=sg * off, free_value=sg * l["free"] * pc, net_c=sg * (gc - vc * 1000 if now else gc), vat_c=sg * vc); out.append(x)
                    stock[l["i"]] += x["pieces"]
                m = lambda f: sum(x[f] for x in out)
                B["deliveries"][e["key"]] = dict(inside=inside, key=e["key"], type=t, id=j["receiving_id"], day=d, at=e["at"], merchant=e["merchant"], cur=e["cur"], pay=e["pay"], lines=out, net=m("net"), vat=m("vat"), total=m("net") + m("vat") * 1000, ll=m("ll"), vat_ll=m("vat_ll"), off=m("off"), net_c=m("net_c"), vat_c=m("vat_c"), ll_k=m("ll_k"), rules=sorted({str(int(x["now"])) for x in out if x["rate"]}), free_value=m("free_value"), list_value=sum(x["pieces"] * cost[x["i"]] for x in out))
            elif t == "expense":
                usd = e["amount"] if e["cur"] == "USD" else to_cents(e["amount"]); B["expenses"][e["key"]] = dict(key=e["key"], day=d, cat=e["cat"], usd=usd, ll=e["amount"] if e["cur"] == "LBP" else e["amount"] * RATE // 100, cur=e["cur"], pay=e["pay"])
    for s in B["sales"].values():   # what the customer really hands over; the shop does not record it
        usd, ll = s["usd"], s["ll"]
        if s["tender"] == "usd": s["cash"] = (usd, 0)
        elif s["tender"] == "ll" or usd < 200: s["cash"] = (0, ll)
        else: part = usd // 200 * 100; s["cash"] = (part, ll - part * RATE // 100)
    B.update(price=price, cost=cost, stock=stock, closing=sum(s * c for s, c in zip(stock, cost)), days=sorted({e["at"][:10] for day in plan for e in day if (e["key"], e["type"]) in done}))
    return B

def selftest():
    """Hand-worked examples from the owner's issues and documents."""
    assert to_cents(110000) == 122 and k1000(122 * RATE, 100) == 110000                      # 110,000 LL is $1.22 (#137)
    assert k1000(25200) == 25000 and k1000(109800) == 110000 and k1000(-500) == -1000
    assert 12 * 1000 - 2 * 1000 + hu(10000 * 11, 100) == 11100                               # 12 with 2 free at $10 plus VAT is $111 (#246)
    s = k1000(50 * 900) * 20; assert s == 900000                                             # 20 x 45,000 LL (#453)
    assert hu(-5, 10) == -1 and hu(4, 10) == 0 and hu(1110 * 11, 111) == 110
    def parts(price, d, D, share):
        """Sells three pieces and returns them one at a time: dollars, pounds and VAT of the sale and of each part."""
        s = close([dict(value(dict(i=0, kind="piece", size=1, unit=price, d=d, rate=11, cost=100, qty=3)), share=share)], D); return [(x["usd"], x["ll"], x["vat"]) for x in [s] + [give_back(s, [[0, 1]]) for _ in range(3)]]
    assert parts(283, 100, 0, 0) == [(764, 687000, 76), (-255, -230000, -25), (-255, -230000, -25), (-254, -227000, -26)]   # 3 x $2.83 less 10% (owner's example in #478)
    assert parts(286, 100, 0, 0) == [(772, 696000, 77), (-257, -231000, -25), (-257, -231000, -25), (-258, -234000, -27)]   # 3 x $2.86 less 10%: here the last part is the largest
    assert parts(99, 0, 70, 21) == [(276, 248000, 27), (-92, -83000, -9), (-92, -83000, -9), (-92, -82000, -9)]            # 3 x $0.99, 7% off the whole sale: 267,000 - 19,000 LL
if __name__ == "__main__":
    selftest(); B = books(*sys.argv[1:2]); S = B["sales"].values(); u = lambda c: f"${c / 100:,.2f}"
    print("sales", sum(not s["ret"] for s in S), "returns", sum(s["ret"] for s in S), "usd", u(sum(s["usd"] for s in S)), "ll", f"{sum(s['ll'] for s in S):,}", "vat", u(sum(s["vat"] for s in S)), "cogs", u(sum(s["cogs"] for s in S)))
    print("bought", u(sum(d["total"] for d in B["deliveries"].values()) / 1000), "expenses", u(sum(e["usd"] for e in B["expenses"].values())), "stock", u(B["opening"]), "->", u(B["closing"]))
