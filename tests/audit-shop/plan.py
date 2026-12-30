"""Makes the item list (CSV) and the whole month of events from one fixed seed. It never talks to the shop.
Usage: python3 plan.py            writes data/items.csv, data/items.json, data/plan.json"""
import csv, glob, html, json, os, random, re, collections
from datetime import datetime, timedelta
from lib import HERE

SEED, N_ITEMS, RATE = 20261101, 4000, 90000
START, DAYS = datetime(2026, 11, 1), 30
EXEMPT_SHARE = 0.25

def cents(ll):
    """LL typed in a form, kept in dollars with two decimals (#137)."""
    return (2 * ll * 100 + RATE) // (2 * RATE)

def shown(c):
    """Dollars kept, shown in LL to the nearest 1,000."""
    return (c * RATE // 100 + 500) // 1000 * 1000

CATS = [("مشروبات", "beverage|juice|water|soda|drink|coffee|tea", 0), ("ألبان وأجبان", "dair|milk|cheese|yogurt|lab", 1), ("سكاكر وشوكولا", "chocolate|cand|sweet|confect|gum|cocoa|dessert", 0),
        ("تسالي", "snack|chip|crisp|cracker|nut|biscuit", 0), ("مونة وحبوب", "cereal|rice|pasta|legume|plant|flour|bread|breakfast|spread", 1), ("معلبات وصلصات", "condiment|sauce|canned|oil|vinegar|pickle|spice", 0),
        ("لحوم وأسماك", "meat|fish|seafood|frozen", 1), ("عناية وتنظيف", "hair|hygiene|beauty|clean|soap", 0), ("متفرقات", "", 0)]
GENERIC = ["خبز عربي", "لبنة بلدية", "زيتون أخضر", "أرز مصري", "سكر أبيض", "ملح بحري", "عدس أحمر", "برغل ناعم", "حمص حب", "طحين أبيض", "زعتر", "سماق", "محارم ورقية", "سائل جلي", "مسحوق غسيل", "أكياس نفايات", "شمع", "بطاريات", "معكرونة", "شاي أسود", "قهوة مطحونة", "دبس رمان", "طحينة", "مربى مشمش", "عسل", "جبنة عكاوي", "حليب كامل الدسم", "عصير برتقال", "مياه معدنية", "شوكولا بالبندق"]
SIZES = ["", " 100g", " 250g", " 500g", " 1kg", " 330ml", " 1L", " 1.5L", " ×6", " 2kg"]

def ean(prefix, n):
    """A made-up barcode with a right check digit."""
    s = f"{prefix}{n:0{12 - len(prefix)}d}"
    return s + str(-sum(int(c) * (3 if i % 2 else 1) for i, c in enumerate(s)) % 10)

def real_products():
    """The downloaded products, Lebanon first. Without a download, the made-up names of GENERIC."""
    seen, out = set(), []
    for f in sorted(glob.glob(f"{HERE}/data/raw/*-*.json"), key=lambda f: ("lebanon" not in f, int(re.search(r"(\d+)\.json", f)[1]), os.path.basename(f))):
        for p in json.load(open(f, encoding="utf8"))["products"]:
            code = p.get("code") or ""
            names = [p.get("product_name_ar"), p.get("product_name"), p.get("product_name_en")]
            name = next((re.sub(r"\s+", " ", html.unescape(n)).strip() for n in names if n and n.strip()), "")
            brand = re.sub(r"\s+", " ", (p.get("brands") or "").split(",")[0]).strip()
            if not re.fullmatch(r"\d{8}|\d{12,13}", code) or code in seen or len(name) < 3 or re.search(r"[<>\\]", name + brand):
                continue
            seen.add(code)
            text = (" ".join(p.get("categories_tags") or []) + " " + name).lower()
            cat = next((i for i, c in enumerate(CATS) if c[1] and re.search(c[1], text)), len(CATS) - 1)
            out.append((code, (f"{name} {brand}" if brand and brand.lower() not in name.lower() else name)[:120], cat, "lebanon" in f))
    return out or [(ean("209911", k), g, k % 9, True) for k, g in enumerate(GENERIC)]

def make_items(R):
    """Names, prices, costs, VAT, stock, boxes, offers and extra barcodes of the items."""
    real = real_products(); items = []; used = {p[0] for p in real}; n = 0
    pool = real[:N_ITEMS - 260]
    for code, name, cat, lb in pool: items.append(dict(barcode=code, name=name, cat=cat, source="real, Lebanon" if lb else "real, other country"))
    for g in GENERIC:
        for z in SIZES[1:9]:
            n += 1; items.append(dict(barcode=ean("209900", n), name=g + z, cat=R.randrange(9), source="local goods, made up"))
    while len(items) < N_ITEMS:
        base = R.choice(pool); n += 1; items.append(dict(barcode=ean("209900", n), name=base[1] + R.choice([" عبوة كبيرة", " عبوة عائلية", " Family size", " Mini", " Light", " عبوة صغيرة"]), cat=base[2], source="variant of a real item"))
    R.shuffle(items)
    for i, it in enumerate(items):
        special = {0: 3000, 1: 5000, 2: 5000, 3: 45_000_000, 4: 27_000_000, 5: 18_000_000}.get(i)
        p = special or int(min(9_000_000, max(8000, R.lognormvariate(11.6, 0.8))))
        p = max(1000, round(p / (1000 if p < 60000 else 5000)) * (1000 if p < 60000 else 5000))
        it["exempt"] = R.random() < (0.62 if CATS[it["cat"]][2] else 0.11)
        it["price"] = cents(p)
        it["cost"] = max(1, round(it["price"] * (1 - R.uniform(0.09, 0.33))))   # wholesale price, VAT included
        it["stock"] = R.randint(3, 12) if p > 2_000_000 else R.randint(20, 220)
        it["reorder"] = R.choice([0, 0, 5, 10]); it["merchant"] = 31 + it["cat"] % 8
        it["weight"] = 1 / (1 + R.random() * 60) ** 1.1 * (0.02 if p > 2_000_000 else 1)
        it["category"] = CATS[it["cat"]][0]; it["packs"] = []; it["extra"] = []; it["id"] = None
    for it in sorted(items, key=lambda i: -i["weight"])[:600]: it["stock"] *= 6   # goods that sell fast start with more stock
    k = 0
    cand = [i for i in range(6, N_ITEMS) if items[i]["price"] < 1500]; popular = sorted(cand, key=lambda i: -items[i]["weight"])
    boxed = popular[:420] + R.sample(popular[420:], 330)
    for i in boxed:
        it = items[i]; small = R.choice([6, 6, 10, 12]); big = small * R.choice([4, 2, 6]); kinds = R.choice([["olba"], ["box"], ["olba", "box"], ["olba", "box"]])
        for kind in kinds:
            q = small if kind == "olba" else big; k += 1
            own = R.random() < 0.6
            it["packs"].append(dict(kind=kind, qty=q, code=ean("209955", k), price_ll=round(shown(it["price"]) * q * R.uniform(0.90, 0.98) / 1000) * 1000 if own else None, cost_ll=round(it["cost"] * 900 * q / 1000) * 1000))
    for i in R.sample(popular[:900], 160):
        it = items[i]; q = R.choice([2, 3, 3, 4, 5]); k += 1
        it["packs"].append(dict(kind="offer", qty=q, code=ean("209966", k), price_ll=round(shown(it["price"]) * q * R.uniform(0.82, 0.95) / 1000) * 1000))
    for i in R.sample(popular[:2000], 300):
        for _ in range(R.choice([1, 1, 2, 3])): k += 1; items[i]["extra"].append(ean("209977", k))
    return items

def make_month(R, items):
    """Every event of the month with its exact values."""
    price = {i: it["price"] for i, it in enumerate(items)}; cost = {i: it["cost"] for i, it in enumerate(items)}
    W = list(range(len(items))); weights = [it["weight"] for it in items]
    events, sales, deliveries, n = [], {}, {}, collections.Counter()
    def key(t): n[t] += 1; return f"{t}{n[t]:05d}"
    def pick(count):
        out = []
        while len(out) < count:
            i = R.choices(W, weights)[0]
            if i not in out: out.append(i)
        return out
    def cart(size=None):
        size = size or min(15, 1 + int(R.expovariate(1 / 3.6))); lines = []
        for i in pick(size):
            it = items[i]; packs = [p for p in range(len(it["packs"]))]
            d = R.choice([5, 10, 10, 15, 20, 7.5, 25, 50]) if R.random() < 0.06 else 0
            if packs and R.random() < 0.3:
                p = R.choices(packs, [1 / it["packs"][x]["qty"] for x in packs])[0]; lines.append(dict(i=i, pack=p, qty=R.choice([1, 1, 1, 2, 3]), disc=d))
                if R.random() < 0.15: lines.append(dict(i=i, pack=None, qty=R.randint(1, 3), disc=0))
            else:
                big = it["price"] > 2000
                q = 1 if big else R.choices([1, 2, 3, 4, 5, 6, 12, 24, 30], [68, 17, 6, 3, 2, 2, 1, 0.5, 0.5])[0]
                l = dict(i=i, pack=None, qty=q, disc=d)
                if it["extra"] and R.random() < 0.6: l["scan"] = R.choice(it["extra"])
                lines.append(l)
        return lines[:15]
    def offer(l): return l["pack"] is not None and items[l["i"]]["packs"][l["pack"]]["kind"] == "offer"
    def tender(): return R.choices(["usd", "ll", "mix"], [35, 45, 20])[0]
    # One line with everything off, one free sale and the very cheap and very expensive items are placed by hand.
    forced = {(2, 40): dict(lines=[dict(i=3, pack=None, qty=1, disc=0), dict(i=0, pack=None, qty=7, disc=0)], disc=0), (3, 41): dict(lines=[dict(i=0, pack=None, qty=1, disc=0)], disc=0), (4, 42): dict(lines=[dict(i=1, pack=None, qty=30, disc=15), dict(i=4, pack=None, qty=2, disc=5)], disc=10),
              (5, 43): dict(lines=[dict(i=6, pack=None, qty=1, disc=100), dict(i=7, pack=None, qty=2, disc=0)], disc=0), (6, 44): dict(lines=[dict(i=8, pack=None, qty=2, disc=0), dict(i=9, pack=None, qty=1, disc=0)], disc=50), (7, 45): dict(lines=[dict(i=5, pack=None, qty=3, disc=2.5), dict(i=2, pack=None, qty=11, disc=33)], disc=7.5)}
    for d in range(DAYS):
        day = START + timedelta(days=d); wd = day.weekday(); target = round(150 * {4: 1.12, 5: 1.25, 6: 0.85}.get(wd, 0.95) * R.uniform(0.93, 1.07))
        late = wd in (5, 6) and d > 0   # the night of Friday and Saturday runs until 00:45 of the next date
        slots = ([5 * k for k in range(0, 9)] if late else []) + list(range(450, 1380, 5))
        till = {}
        for t in "AB":
            m = R.sample(slots, target // 2 + 12); till[t] = sorted(m) if d else []   # the client has deliveries and no sales on the first day
        price_slots = set(R.sample(range(452, 1375, 5), 4))
        day_events = []
        for t in "AB":
            held = None; count = 0
            for idx, m in enumerate(till[t]):
                user = {"A": ("cashier1", "cashier2"), "B": ("cashier3", "cashier4")}[t][0 if 450 <= m < 900 else 1]
                e = dict(at=(day + timedelta(minutes=m)).isoformat(sep=" "), who=t, user=user)
                r = R.random(); f = forced.pop((d, idx), None) if t == "A" else None
                back = [s for s in sales.values() if s["at"] < e["at"] and s["day"] >= d - 12 and any(l["left"] and not offer(l) for l in s["lines"])]
                if held and (idx - held[1] >= 2 or idx == len(till[t]) - 1 or R.random() < 0.5):
                    e.update(type="resume", key=held[0]["key"], lines=held[0]["lines"], disc=held[0]["disc"], tender=tender()); held = None
                elif f: e.update(type="sale", key=key("S"), tender=tender(), **f)
                elif r < 0.022 and not held and idx < len(till[t]) - 1:
                    e.update(type="hold", key=key("S"), lines=cart(), disc=R.choice([0, 0, 5, 10])); held = (e, idx)
                elif r < 0.036: e.update(type="cancel", key=key("C"), lines=cart(R.randint(1, 5)), disc=0)
                elif r < 0.062 and back:
                    s = R.choice(back) if R.random() < 0.6 else max(back, key=lambda s: s["at"]); full = R.random() < 0.35; take = []
                    can = [k for k, l in enumerate(s["lines"]) if l["left"] and not offer(l)]
                    for k in can if full else R.sample(can, R.randint(1, max(1, (len(can) + 1) // 2))):
                        l = s["lines"][k]; q = l["left"] if full else R.randint(1, l["left"]); l["left"] -= q; take.append([k, q])
                    e.update(type="return", key=key("R"), of=s["key"], take=sorted(take), tender="usd" if R.random() < 0.5 else "ll")
                elif r < 0.072:
                    ls = []
                    for i in pick(R.randint(1, 2)):
                        bx = [p for p, x in enumerate(items[i]["packs"]) if x["kind"] != "offer"]
                        ls.append(dict(i=i, pack=R.choice(bx) if bx and R.random() < 0.5 else None, qty=R.randint(1, 2), disc=0))
                    e.update(type="loose", key=key("L"), lines=ls, disc=0, tender="ll")
                else:
                    e.update(type="sale", key=key("S"), lines=cart(), disc=R.choice([2, 2.5, 3, 5, 5, 10, 10, 15, 20, 30]) if R.random() < 0.075 else 0, tender=tender())
                if e["type"] in ("sale", "resume"):
                    sales[e["key"]] = dict(key=e["key"], at=e["at"], day=d, lines=[dict(l, left=l["qty"]) for l in e["lines"]])
                day_events.append(e)
        busy = {l["i"] for e in day_events if e["type"] == "hold" for l in e["lines"]}
        for m in sorted(price_slots):
            i = next(x for x in iter(lambda: R.choices(W, weights)[0], None) if x > 9 and x not in busy)
            up = R.choice([1.05, 1.1, 0.95, 1.08]); kind = R.choice(["price", "cost", "both"])
            e = dict(at=(day + timedelta(minutes=m)).isoformat(sep=" "), who="K", user="keeper", type="reprice", key=key("P"), i=i, price_ll=None, cost_ll=None)
            if kind != "cost": e["price_ll"] = max(1000, round(shown(price[i]) * up / 1000) * 1000); price[i] = cents(e["price_ll"])
            if kind != "price": e["cost_ll"] = max(1000, round(shown(cost[i]) * up / 1000) * 1000); cost[i] = cents(e["cost_ll"])
            day_events.append(e)
        kslots = iter(sorted(R.sample(range(480, 1080, 5), 24)))
        for _ in range(R.randint(5, 10) if wd != 6 else R.randint(5, 6)):
            m = next(kslots); merchant = R.randint(31, 38); cur = R.choice(["USD", "LBP"]); lines = []
            mine = [i for i in pick(60) if items[i]["merchant"] == merchant and items[i]["price"] < 20000][:R.randint(3, 10)] or [R.randrange(10, 900)]
            for i in mine:
                it = items[i]; bx = [p for p, x in enumerate(it["packs"]) if x["kind"] != "offer"]; pk = R.choice(bx) if bx and R.random() < 0.7 else None
                base = cost[i] * R.uniform(0.96, 1.03); size = it["packs"][pk]["qty"] if pk is not None else 1
                q = max(1, round(min(R.choice([24, 36, 48, 60]), 45000 / max(cost[i], 1)) / size)) if size > 1 else max(2, round(min(R.choice([12, 20, 24, 48, 60]), 45000 / max(cost[i], 1))))
                typed = max(1, round(base * size)) if cur == "USD" else max(1000, round(base * size * 900 / 1000) * 1000)
                free = max(1, q // 10) if q >= 4 and R.random() < 0.22 else 0; r = R.random(); dt, dv = "pct", 0
                if r < 0.15: dv = R.choice([2, 3, 5, 7.5, 10])
                elif r < 0.24:
                    dt = "fix"; g = typed * (q - free); dv = max(1, round(g * 0.04)) if cur == "USD" else max(1000, round(g * 0.04 / 1000) * 1000)
                lines.append(dict(i=i, pack=pk, qty=q, free=free, price=typed, dt=dt, dv=dv))
            e = dict(at=(day + timedelta(minutes=m)).isoformat(sep=" "), who="K", user="keeper", type="receive", key=key("D"), merchant=merchant, cur=cur, pay=R.choices(["Cash", "External"], [6, 4])[0], lines=lines, ref=f"INV-{n['D']:04d}")
            deliveries[e["key"]] = dict(e, day=d); day_events.append(e)
        if d > 0 and R.random() < 0.65:
            m = next(kslots); olds = [x for x in deliveries.values() if x["day"] < d and x["day"] > d - 8 and not x.get("back")]
            x = R.choice(olds); e = dict(at=(day + timedelta(minutes=m)).isoformat(sep=" "), who="K", user="keeper", merchant=x["merchant"], cur=x["cur"], pay=x["pay"])
            if R.random() < 0.4: x["back"] = 1; e.update(type="mreturn_full", key=key("B"), of=x["key"], lines=x["lines"])
            else:
                l = R.choice(x["lines"]); e.update(type="mreturn", key=key("B"), lines=[dict(l, qty=max(1, l["qty"] // 6), free=0, dt="pct", dv=0)])
            day_events.append(e)
        ex = [(R.choice([4, 5, 7]), R.randint(2, 25) * 50000, "LBP", "Cash") for _ in range(R.randint(1, 3))]
        if R.random() < 0.3: ex.append((6, R.randint(10, 90) * 100 + R.choice([0, 50, 99]), "USD", R.choice(["Cash", "External"])))
        if d == 0: ex.append((2, 120000, "USD", "External"))
        if d in (4, 19): ex.append((1, 31_350_000, "LBP", "External"))
        if d == 27: ex += [(3, 45000, "USD", "Cash"), (3, 40000, "USD", "Cash"), (3, 40000, "USD", "External")]
        for c, a, cur, pay in ex:
            m = next(kslots); day_events.append(dict(at=(day + timedelta(minutes=m)).isoformat(sep=" "), who="K", user="keeper", type="expense", key=key("E"), cat=c, amount=a, cur=cur, pay=pay))
        # Deliveries placed by hand on the first day, so that every kind is there, and their returns on the first and the second day.
        def hand(m, t, k, **more):
            """Adds one event of the keeper at minute m."""
            e = dict(at=(day + timedelta(minutes=m)).isoformat(sep=" "), who="K", user="keeper", type=t, key=k, **more); day_events.append(e); return e
        if d == 0:
            box = lambda kind, ex: next((i, p) for i in W[10:] for p, x in enumerate(items[i]["packs"]) if x["kind"] == kind and items[i]["exempt"] == ex and items[i]["price"] < 20000 and i not in taken and not taken.add(i))
            one = lambda ex: next((i, None) for i in W[10:] if items[i]["exempt"] == ex and 200 < items[i]["price"] < 3000 and i not in taken and not taken.add(i))
            taken = set(); m = 1085
            for cur in ("USD", "LBP"):
                for pay in ("Cash", "External"):
                    lines = []
                    for (i, pk), qty, free, dt, dv in ((one(False), 12, 2, "pct", 0), (one(True), 10, 0, "pct", 5), (box("olba", False), 6, 1, "pct", 7.5), (box("box", False), 5, 0, "fix", 4), (box("olba", True), 4, 1, "pct", 0), (one(False), 7, 0, "fix", 1)):
                        size = items[i]["packs"][pk]["qty"] if pk is not None else 1; c = cost[i] * size
                        lines.append(dict(i=i, pack=pk, qty=qty, free=free, price=c if cur == "USD" else max(1000, round(c * 900 / 1000) * 1000), dt=dt, dv=dv if dt == "pct" else dv * 25 if cur == "USD" else dv * 23000))
                    x = hand(m, "receive", f"H{cur}{pay}", merchant=31 + len(taken) % 8, cur=cur, pay=pay, lines=lines, ref=f"HAND-{m}"); deliveries[x["key"]] = dict(x, day=d, back=1); m += 5
            hand(m, "mreturn", "HBpart", merchant=33, cur="USD", pay="Cash", lines=[dict(lines[2], price=cost[lines[2]["i"]] * items[lines[2]["i"]]["packs"][lines[2]["pack"]]["qty"], qty=1, free=0, dt="pct", dv=0)])
            x = deliveries["HUSDExternal"]; hand(m + 5, "mreturn_full", "HBfull0", of="HUSDExternal", merchant=x["merchant"], cur="USD", pay="External", lines=x["lines"])
        if d == 1:
            for z, k in enumerate(("HUSDCash", "HLBPCash", "HLBPExternal")): x = deliveries[k]; hand(1085 + 5 * z, "mreturn_full", f"HBfull{z + 1}", of=k, merchant=x["merchant"], cur=x["cur"], pay=x["pay"], lines=x["lines"])
        events.append(sorted(day_events, key=lambda e: (e["at"], e["who"])))
    return events

if __name__ == "__main__":
    os.makedirs(f"{HERE}/data", exist_ok=True); R = random.Random(SEED); items = make_items(R); month = make_month(R, items)
    head = "Id,Barcode,Item Name,Category,Supplier ID,Cost Price,Unit Price,Tax 1 Name,Tax 1 Percent,Tax 2 Name,Tax 2 Percent,Reorder Level,Description,Allow Alt Description,Item has Serial Number,Image,HSN,Stock Type,Tax Mode,Tax Exemption Reason,location_stock".split(",")
    d2 = lambda c: f"{c // 100}.{c % 100:02d}"
    with open(f"{HERE}/data/items.csv", "w", newline="", encoding="utf-8-sig") as f:
        w = csv.writer(f); w.writerow(head)
        for it in items:
            w.writerow(["", it["barcode"], it["name"], it["category"], it["merchant"], d2(it["cost"]), d2(it["price"]), "", "", "", "", it["reorder"], "", "", "", "", "", "stock", "no vat" if it["exempt"] else "default", "exempt" if it["exempt"] else "", it["stock"]])
    codes = [c for it in items for c in [it["barcode"], *it["extra"], *(p["code"] for p in it["packs"])]]; assert len(codes) == len(set(codes)), "a barcode is used twice"
    json.dump(items, open(f"{HERE}/data/items.json", "w", encoding="utf8"), ensure_ascii=False); json.dump(month, open(f"{HERE}/data/plan.json", "w", encoding="utf8"), ensure_ascii=False)
    c = collections.Counter(e["type"] for d in month for e in d); print(len(items), collections.Counter(i["source"] for i in items)); print("exempt", sum(i["exempt"] for i in items), "boxes", sum(1 for i in items for p in i["packs"] if p["kind"] != "offer"), "offers", sum(1 for i in items for p in i["packs"] if p["kind"] == "offer")); print(dict(c), "sales per day", (c["sale"] + c["resume"]) / DAYS, "lines", sum(len(e["lines"]) for d in month for e in d if e["type"] in ("sale", "resume")) / (c["sale"] + c["resume"]))
