"""Reads every report from the shop's own pages, signed in as the admin, and compares it with the books and with the other reports.
Usage: python3 compare2.py [main|clean]     writes results/<name>-reports.json and prints a short table."""
import json, re, sys
from collections import defaultdict
from concurrent.futures import ThreadPoolExecutor
from datetime import date, timedelta
from lib import HERE, Refused, Session, Shop, at, shop_name
from ledger import RATE, before_vat, books, hu
name = shop_name(sys.argv); shop = Shop(name); B = books(name); items = json.load(open(f"{HERE}/data/items.json", encoding="utf8")); days = B["days"]; first, last = days[0], days[-1]
last_sale = max(s["day"] for s in B["sales"].values()); last = max(last, last_sale)
shop.set_clock(at(f"{date.fromisoformat(last) + timedelta(days=1)} 09:00:00")); import threading
shop.sql("UPDATE ospos_employees SET language='english', language_code='en' WHERE username='owner'")   # the labels are read in English; put back at the end
own_session = threading.local(); managers = ["owner", "admin"]
class Each:
    """Gives every thread its own signed-in session, because an account can be signed in only once."""
    def __getattr__(self, n):
        if not hasattr(own_session, "s"): own_session.s = Session(shop, managers.pop()); own_session.s.login()
        return getattr(own_session.s, n)
S = Each(); pool = ThreadPoolExecutor(2)
T = []   # report, filter, period, figure, books, shop

def num(t):
    """A shown amount as cents, or a plain number as it is; pounds stay pounds."""
    t = re.sub(r"<[^>]+>", "", str(t or "0")).replace(",", "").replace("\u200e", "").replace("−", "-").strip(); neg = "-" in t; ll = "LL" in t or "ل" in t; dollar = "$" in t
    m = re.search(r"\d+(\.\d+)?", t); v = m[0] if m else "0"
    if ll: r = round(float(v))
    elif dollar or "." in v: w, _, f = v.partition("."); r = int(w) * 100 + int((f + "00")[:2])
    else: r = int(v)
    return -r if neg else r

def page(p):
    """Reads a report page: its rows, and the totals printed below them."""
    h = S.get(p)
    if re.search(r"/reports/(detailed_sales|detailed_receivings|specific_customers|specific_employees|specific_discounts|specific_suppliers)/", p):
        for attempt in range(4):
            ids = S.json_get(p + "?part=ids")["ids"]
            rows = []
            changed = False
            for offset in range(0, len(ids), 500):
                group = ids[offset:offset + 500]
                result = S.json_get(p + "?part=rows&ids=" + "-".join(map(str, group)))
                if result.get("changed"):
                    changed = True
                    break
                rows.extend(result["rows"])
            if changed:
                continue
            last_id = max((int(str(key).split("_", 1)[0]) for key in ids), default=0)
            totals = S.json_get(p + "?part=totals&last=" + str(last_id))
            if totals.get("count") == len(ids) and totals.get("id_sum") == sum(int(str(key).split("_", 1)[0]) for key in ids):
                part = totals["html"]
                break
        else:
            raise RuntimeError(f"Paged report changed repeatedly while reading {p}")
    else:
        m = re.search(r"\bdata: (\[.*?\])(?:,\s*\n|\n)", h, re.S); rows = json.loads(m[1]) if m else []
        i = h.find('id="report_summary"'); part = h[i:h.find("<script", i)] if i > 0 else ""
    tot = dict(re.findall(r"([^:<>]+?):\s*([-−|\d.,$ LL]*\d[-|\d.,$ LL]*)", re.sub(r"\s+", " ", re.sub(r"<[^>]+>", "\n", part).replace("\n", " | "))))
    return rows, {k.strip(" |"): num(v) for k, v in tot.items()}

def put(report, filt, period, figure, want, got):
    """Notes one compared figure."""
    T.append((report, filt, period, figure, want, got))
def agg(xs, by=None):
    """Adds up sales from the books, in groups."""
    f = lambda: dict(n=0, qty=0, total=0, vat=0, ll=0, cost=0, paid=0); g = defaultdict(f)
    for s in xs: r = g[by(s) if by else 0]; r["n"] += 1; r["qty"] += sum(x["pieces"] for x in s["lines"]); r["total"] += s["usd"]; r["vat"] += s["vat"]; r["ll"] += s["ll"]; r["paid"] += s["cogs"]; r["cost"] += sum(before_vat(x) for x in s["lines"])
    for r in g.values(): r["cost"] = hu(r["cost"], 111)
    return g
def lagg(xs, by):
    """Adds up sale lines from the books, in groups."""
    g = defaultdict(lambda: dict(qty=0, total=0, cost=0))
    for s in xs:
        for x in s["lines"]: r = g[by(x)]; r["qty"] += x["pieces"]; r["total"] += x["net"] - x["share"]; r["cost"] += before_vat(x)
    for r in g.values(): r["cost"] = hu(r["cost"], 111)
    return g

allsales = list(B["sales"].values()); FILTER = {"complete": allsales, "sales": [s for s in allsales if not s["ret"]], "returns": [s for s in allsales if s["ret"]]}
d0 = date.fromisoformat(first); periods = {"month": (first, last)}
for k in range(5):
    f = d0 + timedelta(days=7 * k); t = min(f + timedelta(days=6), date.fromisoformat(last))
    if str(f) <= last and (str(f), str(t)) != (first, last): periods[f"week {k + 1}"] = (str(f), str(t))
users = {"admin": "1", "cashier1": "12", "cashier2": "13", "cashier3": "14", "cashier4": "15"}
names = {"12": "كاشير أول", "13": "كاشير ثاني", "14": "كاشير ثالث", "15": "كاشير رابع"}
own = defaultdict(dict)   # what each report says in total, to compare reports with each other

def sales_reports(P, f, t, F, xs0):
    """Compares the sales reports of one period and one filter."""
    xs = [s for s in xs0 if f <= s["day"] <= t]; g = agg(xs)[0]; u = f"{f}/{t}/{F}/all"
    want = {"Subtotal": g["total"] - g["vat"], "Tax": g["vat"], "Total": g["total"], "Wholesale": g["cost"], "Profit": g["total"] - g["vat"] - g["cost"], "Total (LBP)": g["ll"]}
    kinds = ["sales", "categories", "items", "employees", "taxes", "sales_taxes", "suppliers", "discounts"] if P == "month" else ["sales", "categories"]
    for k in kinds:
        rows, tot = page(f"/reports/summary_{k}/{u}" + ("/0" if k == "discounts" else "")); R = f"summary {k}"
        if g["n"] and not {"Subtotal", "Tax", "Total", "Wholesale", "Profit"} <= set(tot): sys.exit(f"{R} {F} {P}: a total is missing on the page, found {list(tot)}")
        for n, v in tot.items():
            if n in want: put(R, F, P, n, want[n], v)
        own[P, F][k] = tot; col = lambda c: sum(num(r[c]) for r in rows)
        if k in ("sales", "categories", "items", "employees", "suppliers"):
            for c, n in (("quantity", "pieces"), ("subtotal", "Subtotal"), ("tax", "Tax"), ("total", "Total"), ("cost", "Wholesale"), ("profit", "Profit")): put(R + " (rows added up)", F, P, n, g["qty"] if n == "pieces" else want[n], col(c))
        if k == "sales":
            put(R, F, P, "number of sales", g["n"], col("sales")); put(R + " (rows added up)", F, P, "Total (LBP)", g["ll"], col("lbp_total")); gd = agg(xs, lambda s: s["day"])
            if P == "month":
                for r in rows:
                    m, d, y = r["sale_date"].split("/"); w = gd[f"{y}-{m}-{d}"]
                    for c, v in (("sales", w["n"]), ("quantity", w["qty"]), ("tax", w["vat"]), ("total", w["total"]), ("lbp_total", w["ll"]), ("cost", w["cost"]), ("profit", w["total"] - w["vat"] - w["cost"])): put(R + " per day", F, f"{y}-{m}-{d}", c, v, num(r[c]))
        if k == "categories" and P == "month":
            gc = lagg(xs, lambda x: items[x["i"]]["category"])
            for r in rows:
                for c, q in (("quantity", "qty"), ("total", "total"), ("cost", "cost")): put(R + " per row", F, r["category"], c, gc[r["category"]][q], num(r[c]))
        if k == "items":
            gi = lagg(xs, lambda x: (items[x["i"]]["name"].encode("utf-16", "surrogatepass").decode("utf-16"))); seen = defaultdict(lambda: defaultdict(int)); names_n = defaultdict(int)
            for r in rows:
                for c in ("quantity", "total", "cost"): seen[r["item_name"]][c] += num(r[c])
            for nme, r in seen.items():
                if nme in gi:
                    for c, q in (("quantity", "qty"), ("total", "total"), ("cost", "cost")): put(R + " per item", F, nme, c, gi[nme][q], r[c])
            put(R, F, P, "different item names", len(gi), len(seen))
        if k == "employees":
            ge = agg(xs, lambda s: names[users[s["user"]]])
            for r in rows:
                for c, q in (("sales", "n"), ("quantity", "qty"), ("tax", "vat"), ("total", "total"), ("cost", "cost")): put(R + " per person", F, r["employee_name"], c, ge[r["employee_name"]][q], num(r[c]))
        if k == "taxes":
            gt = lagg(xs, lambda x: x["rate"])
            for r in rows: rate = round(float(r["tax_percent"].strip("%"))); put(R, F, P, f"Total at {rate}%", gt[rate]["total"], num(r["total"])); put(R, F, P, f"VAT at {rate}%", g["vat"] if rate else 0, num(r["tax"]))
        if k == "sales_taxes": put(R, F, P, "VAT rows", g["vat"], col("tax"))
        if k == "discounts":
            gd = defaultdict(lambda: [0, 0])
            for s in xs:
                for x in s["lines"]:
                    if x["d"]: gd[x["d"]][0] += 1; gd[x["d"]][1] += x["off"]
            put(R, F, P, "lines with a discount", sum(v[0] for v in gd.values()), sum(num(r["count"]) for r in rows)); put(R, F, P, "discount given on lines", sum(v[1] for v in gd.values()), col("total"))
            put(R, F, P, "discount given, whole sales included", sum(s["line_off"] + s["pool"] for s in xs), col("total"))
    if P == "month":
        rows, tot = page(f"/reports/detailed_sales/{u}"); by = {s["sale_id"]: s for s in xs}; own[P, F]["detailed"] = tot
        for n, v in tot.items():
            if n in want: put("detailed sales", F, P, n, want[n], v)
        put("detailed sales", F, P, "total line shown", 1, int("Total" in tot))
        put("detailed sales", F, P, "number of rows", len(xs), len(rows))
        for r in rows:
            s = by.get(int(r["id"])); c0 = agg([s])[0]["cost"] if s else 0
            if not s: put("detailed sales", F, r["id"], "unknown sale", 0, 1); continue
            for c, v in (("total", s["usd"]), ("tax", s["vat"]), ("subtotal", s["usd"] - s["vat"]), ("lbp_total", s["ll"]), ("cost", c0), ("profit", s["usd"] - s["vat"] - c0), ("quantity", sum(x["pieces"] for x in s["lines"]))): put("detailed sales per sale", F, f"POS {s['sale_id']}", c, v, num(r[c]))
        for un, i in users.items():
            if un == "admin": continue
            e = agg([s for s in xs if s["user"] == un])[0]; rows, tot = page(f"/reports/specific_employees/{f}/{t}/{i}/{F}")
            for n, v in (("Tax", e["vat"]), ("Total", e["total"]), ("Wholesale", e["cost"])): put("one employee", F, un, n, v, tot.get(n, 0))

def other_reports(P, f, t):
    """Compares deliveries, expenses and payments of one period."""
    dl = [d for d in B["deliveries"].values() if f <= d["day"] <= t]; ex = [e for e in B["expenses"].values() if f <= e["day"] <= t]
    for k, sub in (("all", dl), ("receiving", [d for d in dl if d["type"] == "receive"]), ("returns", [d for d in dl if d["type"] != "receive"])):
        rows, tot = page(f"/reports/detailed_receivings/{f}/{t}/{k}/all/all"); put("receivings", k, P, "number", len(sub), len(rows)); put("receivings", k, P, "Total", hu(sum(d["total"] for d in sub), 1000), tot.get("Total", 0)); put("receivings", k, P, "VAT", sum(d["vat"] for d in sub), tot.get("VAT", 0)); put("receivings", k, P, "Total (LBP)", sum(d["ll"] for d in sub), tot.get("Total (LBP)", 0))
        put("receivings", k, P, "Total (rows added up)", hu(sum(d["total"] for d in sub), 1000), sum(num(r["total"]) for r in rows))
    if P == "month":
        for m in range(31, 39):
            rows, tot = page(f"/reports/detailed_receivings/{f}/{t}/all/all/{m}"); sub = [d for d in dl if d["merchant"] == m]; put("receivings per merchant", "all", m, "Total", hu(sum(d["total"] for d in sub), 1000), tot.get("Total", 0)); put("receivings per merchant", "all", m, "VAT", sum(d["vat"] for d in sub), tot.get("VAT", 0))
    rows, tot = page(f"/reports/summary_expenses_categories/{f}/{t}/complete"); put("expenses", "-", P, "Total Amount", sum(e["usd"] for e in ex), tot.get("Total Amount", 0)); put("expenses", "-", P, "number", len(ex), sum(num(r["count"]) for r in rows))
    rows, tot = page(f"/reports/summary_payments/{f}/{t}"); s1, s2 = agg([s for s in FILTER["sales"] if f <= s["day"] <= t])[0], agg([s for s in FILTER["returns"] if f <= s["day"] <= t])[0]
    put("payments", "-", P, "sales", s1["total"], num(rows[0]["trans_payments"])); own[P, "complete"]["payments_rows"] = rows
    if len(rows) > 1:
        for r in rows[1:]:
            if "eturn" in (r["trans_type"] or ""): put("payments", "-", P, "returns", s2["total"], num(r["trans_payments"]) or -num(r["trans_refunded"]))

def figures(f, t, P):
    """Compares the Show sales page of one period."""
    j = S.json_get(f"/sales/periodFigures?period=range&start_date={f}&end_date={t}"); xs = [s for s in allsales if f <= s["day"] <= t]; g = agg(xs)[0]; dl = [d for d in B["deliveries"].values() if f <= d["day"] <= t]; ex = [e for e in B["expenses"].values() if f <= e["day"] <= t]
    bought = hu(sum(d["total"] for d in dl), 1000); cd = hu(sum(d["total"] for d in dl if d["pay"] == "Cash"), 1000); ce = sum(e["usd"] for e in ex if e["pay"] == "Cash"); allx = sum(e["usd"] for e in ex); ip = j["item_profit"]; R = "Show sales"
    for n, w, v in (("sold", g["total"], j["sold"]["store"]), ("sold LL", g["ll"], j["sold"]["lbp"]), ("sales", sum(not s["ret"] for s in xs), j["sales_count"]), ("returns", sum(s["ret"] for s in xs), j["returns_count"]), ("bought", bought, j["bought"]), ("expenses", allx, j["expenses"]), ("net", g["total"] - bought - allx, j["net"]),
                    ("sales before VAT", g["total"] - g["vat"], ip["sales_before_tax"]), ("cost", g["cost"], ip["cost"]), ("cost with VAT", g["paid"], ip["cost_with_tax"]), ("profit before VAT", g["total"] - g["vat"] - g["cost"], ip["profit_before_tax"]), ("profit with VAT", g["total"] - g["paid"], ip["profit_with_tax"]),
                    ("drawer: cash in", g["total"], j["drawer"]["cash_in"]), ("drawer: deliveries", cd, j["drawer"]["receivings"]), ("drawer: expenses", ce, j["drawer"]["expenses"]), ("drawer: total", g["total"] - cd - ce, j["drawer"]["total"])): put(R, "-", P, n, w, num(v))
    return j
jobs = [pool.submit(sales_reports, P, f, t, F, x) for P, (f, t) in periods.items() for F, x in FILTER.items()] + [pool.submit(other_reports, P, f, t) for P, (f, t) in periods.items()] + [pool.submit(figures, f, t, P) for P, (f, t) in periods.items()] + [pool.submit(figures, d, d, d) for d in days if len(days) > 1]
for x in jobs: x.result()
rows, tot = pool.submit(page, "/reports/inventory_summary/all/all").result(); put("stock value", "-", "end", "Total Inventory Value", B["closing"], tot["Total Inventory Value"]); put("stock value", "-", "end", "Total Quantity", sum(B["stock"]), tot["Total Quantity"]); put("stock value", "-", "end", "Total Inv. Retail Value", sum(s * p for s, p in zip(B["stock"], B["price"])), tot["Total Inv. Retail Value"])
gs = {it["barcode"]: i for i, it in enumerate(items)}
for r in rows: i = gs[r["item_number"]]; put("stock value per item", "-", r["item_number"], "subtotal", B["stock"][i] * B["cost"][i], num(r["subtotal"])); put("stock value per item", "-", r["item_number"], "quantity", B["stock"][i], num(r["quantity"]))
for (P, F), k in own.items():   # the reports against each other
    for r, tot in k.items():
        if r != "payments_rows":
            for n, v in tot.items():
                if n in k["sales"]: put("reports against each other", F, P, f"{r}: {n}", k["sales"][n], v)
sample = [s for s in allsales if s["day"] <= days[len(days) // 2]][::max(1, len(allsales) // 120)]
def reopen(s):
    """Opens an old receipt again. It must still show its first amounts."""
    h = re.sub(r"<[^>]+>", " ", S.get(f"/sales/receipt/{s['sale_id']}")); u = f"{abs(s['usd']) // 100:,}.{abs(s['usd']) % 100:02d}"
    return s, u in h, f"{abs(s['ll']):,}" in h
for s, x, y in pool.map(reopen, sample): put("old receipts reopened", "-", f"POS {s['sale_id']}", "dollar total shown", 1, int(x)); put("old receipts reopened", "-", f"POS {s['sale_id']}", "LL total shown", s["ll"], s["ll"] if y else 0)
shop.sql("UPDATE ospos_employees SET language='arabic', language_code='ar-LB' WHERE username='owner'")
json.dump([dict(zip(("report", "filter", "period", "figure", "books", "shop"), r)) for r in T], open(f"{HERE}/results/{name}-reports.json", "w", encoding="utf8"), ensure_ascii=False)
bad = defaultdict(list); cnt = defaultdict(int)
for r in T:
    cnt[r[0]] += 1
    if r[4] != r[5]: bad[r[0], r[3]].append(r)
print(len(T), "figures compared,", sum(map(len, bad.values())), "differ;", "reports with no difference:", ", ".join(k for k in cnt if not any(b[0] == k for b in bad)))
for (r, fig), v in sorted(bad.items()): w = max(v, key=lambda x: abs(x[5] - x[4])); print(f"{r} | {fig}: {len(v)} differ, largest {w[5] - w[4]:,} ({w[1]}, {w[2]}: books {w[4]:,}, shop {w[5]:,})")
