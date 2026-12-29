"""Works through the plan in the shop with signed-in requests, and writes what really happened to a journal.
Usage: python3 run.py import | boxes | days FROM TO [main|clean]
It can be stopped and started again: only events with an answer from the shop are in the journal."""
import json, os, re, sys, threading, time
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta
from lib import HERE, Refused, Session, Shop, at, shop_name

items = json.load(open(f"{HERE}/data/items.json", encoding="utf8")); plan = json.load(open(f"{HERE}/data/plan.json", encoding="utf8"))
name = shop_name(sys.argv); shop = Shop(name); JOURNAL = f"{HERE}/data/journal-{name}.jsonl"; lock = threading.Lock()
done = {}
if os.path.exists(JOURNAL):
    for l in open(JOURNAL, encoding="utf8"): j = json.loads(l); done[j["key"] + ":" + j["type"]] = j
plan_of = {e["key"]: e for d in plan for e in d if e["type"] != "hold"}

def note(e, **more):
    """Writes a finished event to the journal."""
    j = dict(key=e["key"], type=e["type"], at=e["at"], user=e["user"], **more)
    with lock:
        done[e["key"] + ":" + e["type"]] = j
        with open(JOURNAL, "a", encoding="utf8") as f: f.write(json.dumps(j, ensure_ascii=False) + "\n")

def text(h):
    """The words of a page."""
    return re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", h)).strip()

def check(page, what):
    """Raises Refused when the page shows an error message."""
    m = re.search(r'<div class="alert alert-dismissible alert-danger">(.*?)</div>', page, re.S)
    if m and text(m[1]): raise Refused(f"{what}: {text(m[1])[:300]}")
    return page

def code(l):
    """The barcode of a planned line: of its box or offer, or of the item."""
    it = items[l["i"]]
    return it["packs"][l["pack"]]["code"] if l["pack"] is not None else it["barcode"]

def fill(S, lines, disc):
    """Scans every line, then types quantities and discounts, the way the till sends them."""
    page = ""
    for l in lines:
        page = check(S.post("/sales/add", {"item": l.get("scan") or code(l)}), f"scan {code(l)}")
    for n, l in enumerate(lines, 1):
        if l["qty"] != 1 or l["disc"]:
            f = {"quantity": l["qty"], "discount": l["disc"], "discount_type": 0, "location": 1, "description": "", "serialnumber": ""}
            f["price"] = (re.search(rf'<input[^>]*name="price"[^>]*form="cart_{n}"[^>]*>', page) and re.search(r'value="([^"]*)"', re.search(rf'<input[^>]*name="price"[^>]*form="cart_{n}"[^>]*>', page)[0])[1]) or "0"
            page = check(S.post(f"/sales/editItem/{n}", f), f"edit line {n}")
    if disc: page = check(S.post("/sales/setSaleDiscount", {"sale_discount": disc, "sale_discount_type": 0}), "sale discount")
    return page

def due(page):
    """The amount the till asks for."""
    m = re.search(r'<input[^>]*name="amount_tendered"[^>]*>', page)
    return re.search(r'value="([^"]*)"', m[0])[1]

def finish(S, page):
    """Pays and returns the receipt number and the amount."""
    amount = due(page); page = S.post("/sales/addPaymentAndComplete", {"amount_tendered": amount})
    m = re.search(r'id="sale_id">[^<]*?(\d+)\s*</div>', page)
    if not m: check(page, "complete"); raise Refused("complete: no receipt " + text(page)[:300])
    return int(m[1]), amount

def till_event(S, e):
    """Does one planned event of a cashier."""
    t = e["type"]
    if t == "hold":
        fill(S, e["lines"], e["disc"]); check(S.post("/sales/suspend"), "suspend")
        note(e, sale_id=int(shop.one(f"SELECT MAX(sale_id) FROM ospos_sales WHERE sale_status=1 AND employee_id=(SELECT person_id FROM ospos_employees WHERE username='{e['user']}')")))
    elif t == "resume":
        held = done[e["key"] + ":hold"]["sale_id"]; page = check(S.post("/sales/unsuspend", {"suspended_sale_id": held}), "unsuspend")
        i, a = finish(S, page); note(e, sale_id=i, due=a)
    elif t == "cancel":
        fill(S, e["lines"], 0); S.post("/sales/cancel"); note(e)
    elif t == "sale":
        i, a = finish(S, fill(S, e["lines"], e["disc"])); note(e, sale_id=i, due=a)
    else:
        check(S.post("/sales/changeMode", {"mode": "return"}), "mode")
        if t == "loose": page = fill(S, [dict(l, qty=1) for l in e["lines"]], 0)
        if t == "loose":
            for n, l in enumerate(e["lines"], 1):
                for _ in range(l["qty"] - 1): page = check(S.post("/sales/add", {"item": code(l)}), "scan return")
        else:
            src = plan_of[e["of"]]["lines"]; sid = next(done[e["of"] + ":" + k]["sale_id"] for k in ("sale", "resume") if e["of"] + ":" + k in done)
            page = check(S.post("/sales/add", {"item": f"POS {sid}"}), "receipt")
            rows = {int(a): None for a in re.findall(r'id="?cart_(\d+)', page)} or {int(a): None for a in re.findall(r'form="cart_(\d+)"', page)}
            saved = shop.sql(f"SELECT line,item_id,IFNULL(box_kind,''),quantity_purchased,IFNULL(offer_quantity,0),IFNULL(offer_id,0) FROM ospos_sales_items WHERE sale_id={sid} ORDER BY line")
            offer = [r for r in saved if r[5] != "0" and not r[2]]; back = shop.sql(f"SELECT return_line,-SUM(quantity_purchased) FROM ospos_sales_items i JOIN ospos_sales s USING(sale_id) WHERE return_sale_id={sid} AND s.sale_status=0 GROUP BY return_line")
            left = {r[0]: float(r[3]) - next((float(b[1]) for b in back if b[0] == r[0]), 0) for r in saved if r not in offer}
            order = [r for r in saved if r in [x for x in saved if x not in offer] and left[r[0]] > 0]
            want = {str(k + 1): q for k, q in e["take"]}   # saved line numbers follow the order of scanning
            for n, r in enumerate(order, 1):
                size = float(r[4]) if r[2] else 1
                if r[0] not in want: page = check(S.get(f"/sales/deleteItem/{n}"), "drop line")
                elif want[r[0]] * size != left[r[0]]:
                    page = check(S.post(f"/sales/editItem/{n}", {"quantity": want[r[0]] if r[2] else -want[r[0]], "discount_type": 0, "price": 0, "location": 1, "description": "", "serialnumber": ""}), "return quantity")
        i, a = finish(S, page); check(S.post("/sales/changeMode", {"mode": "sale"}), "mode back"); note(e, sale_id=i, due=a)

def fields(page):
    """Reads the values a browser would send from the item form."""
    form = re.search(r'<form[^>]*id="item_form".*?</form>', page, re.S)[0]; out = []
    for tag in re.findall(r"<input[^>]*>|<select.*?</select>|<textarea.*?</textarea>", form, re.S):
        n = re.search(r'name="([^"]+)"', tag)
        if not n or re.search(r'type="(file|submit|button)"', tag) or " disabled" in tag.split(">")[0]: continue
        if tag.startswith("<select"):
            o = re.search(r'<option value="([^"]*)"[^>]*selected', tag) or re.search(r'<option value="([^"]*)"', tag); out.append([n[1], o[1] if o else ""])
        elif tag.startswith("<textarea"): out.append([n[1], re.sub(r"<[^>]+>", "", tag)])
        elif re.search(r'type="(checkbox|radio)"', tag):
            if "checked" in tag: out.append([n[1], re.search(r'value="([^"]*)"', tag)[1]])
        else: v = re.search(r'value="([^"]*)"', tag); out.append([n[1], v[1] if v else ""])
    import html
    return [(a, html.unescape(b)) for a, b in out]

def save_item(S, i, change=None, first=False):
    """Saves the item form with its boxes, offers and barcodes, and optional new prices."""
    it = items[i]; f = fields(S.get(f"/items/view/{it['id']}", ajax=True)); f = [(a, b) for a, b in f if not re.match(r"boxes\[|offers\[|extra_barcodes_", a)]
    if change: f = [(a, str(change[a]) if change.get(a) is not None else b) for a, b in f]
    saved = [] if first else shop.sql(f"SELECT offer_id,offer_number,show_in_quick,ROUND(box_cost*90000/1000)*1000 FROM ospos_item_offers WHERE item_id={it['id']} AND deleted=0")
    b = o = 0
    for p in it["packs"]:
        old = next((r for r in saved if r[1] == p["code"]), ["", "", "0", None])
        if p["kind"] == "offer":
            f += [(f"offers[{o}][quantity]", p["qty"]), (f"offers[{o}][price_lbp]", p["price_ll"]), (f"offers[{o}][offer_number]", p["code"]), (f"offers[{o}][offer_id]", old[0])]; o += 1
        else:
            f += [(f"boxes[{b}][box_kind]", p["kind"]), (f"boxes[{b}][quantity]", p["qty"]), (f"boxes[{b}][cost_lbp]", int(float(old[3])) if old[3] else p["cost_ll"]), (f"boxes[{b}][price_lbp]", p["price_ll"] or ""), (f"boxes[{b}][offer_number]", p["code"]), (f"boxes[{b}][offer_id]", old[0]), (f"boxes[{b}][show_in_quick]", "0")]; b += 1
    if first: f = [(a, str(it["merchant"]) if a == "supplier_id" else b) for a, b in f]   # the CSV import drops the merchant
    if first: f += [("extra_barcodes_added[]", x) for x in it["extra"]]
    r = json.loads(S.post(f"/items/save/{it['id']}", f, ajax=True))
    if not r["success"]: raise Refused(f"item {it['id']}: {r['message']}")

def keeper_event(S, e):
    """Does one planned event of the stock keeper: a delivery, a return, an expense or a new price."""
    t = e["type"]
    if t == "reprice": save_item(S, e["i"], {"unit_price": e["price_ll"], "cost_price": e["cost_ll"]}); return note(e)
    if t == "expense":
        a = e["amount"] if e["cur"] == "USD" else (2 * e["amount"] * 100 + 90000) // 180000   # the form takes dollars only, so the keeper converts
        r = S.json("/expenses/save/-1", {"date": at(e["at"]).strftime("%m/%d/%Y %H:%M:%S"), "amount": f"{a // 100}.{a % 100:02d}", "tax_amount": "", "payment_type": e["pay"], "expense_category_id": e["cat"], "description": e["key"]})
        if not r["success"]: raise Refused(str(r))
        return note(e, expense_id=r["id"])
    S.post("/receivings/changeMode", {"mode": "receive" if t == "receive" else "return"})
    if t == "mreturn_full":
        page = check(S.post("/receivings/add", {"item": f"RECV {done[e['of'] + ':receive']['receiving_id']}"}), "delivery")
    else:
        S.post("/receivings/setSupplier", {"supplier_id": e["merchant"]}); S.post("/receivings/changeCurrency", {"currency": e["cur"]})
        if t == "receive": S.post("/receivings/setReference", {"recv_reference": e["ref"]})
        for l in e["lines"]: check(S.post("/receivings/add", {"item": code(l)}), f"scan {code(l)}")
        for n, l in enumerate(e["lines"], 1):
            it = items[l["i"]]; p = it["packs"][l["pack"]] if l["pack"] is not None else None
            c = lambda v: f"{v // 100}.{v % 100:02d}" if e["cur"] == "USD" else str(v)
            page = check(S.post(f"/receivings/editItem/{n}", {"item_id": it["id"], "price": c(l["price"]), "quantity": l["qty"], "free_quantity": l["free"], "discount": l["dv"] if l["dt"] == "pct" else c(l["dv"]), "discount_type": 0 if l["dt"] == "pct" else 1,
                   "receiving_quantity": p["qty"] if p else 1, "description": "", "serialnumber": "", "pack_unit": p["kind"] if p else "", "price_unit": p["kind"] if p else "piece", "currency": e["cur"]}), f"delivery line {n}")
    page = S.post("/receivings/complete", {"payment_type": e["pay"], "amount_tendered": ""})
    m = re.search(r'id="sale_id">[^<]*?RECV (\d+)', page)
    if not m: check(page, "finish delivery"); raise Refused("finish: " + text(page)[:300])
    note(e, receiving_id=int(m[1]))

def load_ids():
    """Finds the item numbers the shop gave."""
    ids = {r[1]: int(r[0]) for r in shop.sql("SELECT item_id,item_number FROM ospos_items")}
    for it in items: it["id"] = ids.get(it["barcode"])
    if any(it["id"] is None for it in items): sys.exit("Some items are not in the shop. Import first.")

def do_import():
    """Imports the items with the shop's own CSV import."""
    shop.set_clock(at("2026-10-31 09:00:00")); S = Session(shop, "admin").login()
    t = time.time(); raw = open(f"{HERE}/data/items.csv", "rb").read()
    print(S.raw("POST", "/items/importCsvFile", {}, files={"file_path": ("items.csv", raw)}, ajax=True, timeout=600)[2][:1500], round(time.time() - t, 1), "s")

def do_boxes():
    """Adds boxes, offers and extra barcodes through the item form."""
    load_ids(); shop.set_clock(at("2026-10-31 15:00:00")); S = Session(shop, "admin").login(); t = time.time()
    have = {int(r[0]) for r in shop.sql("SELECT item_id FROM ospos_item_offers UNION SELECT item_id FROM ospos_item_barcodes")}
    work = [i for i, it in enumerate(items) if (it["packs"] or it["extra"]) and it["id"] not in have]; bad = 0
    for i in work:
        try: save_item(S, i, first=True)
        except Refused as x: bad += 1; print(x)
    print(len(work), "items saved with boxes, offers or more barcodes,", bad, "refused,", round(time.time() - t), "s")

def do_days(a, b):
    """Runs the days. All events of one time go out together, then the clock moves on."""
    load_ids(); sessions = {}; t0 = time.time(); fails = 0
    def session(u):
        with lock:
            if u not in sessions: sessions[u] = Session(shop, u)
            return sessions[u]
    for d in range(a - 1, b):
        slots = {}
        for e in plan[d]:
            if e["key"] + ":" + e["type"] not in done: slots.setdefault(e["at"], []).append(e)
        for u in {e["user"] for x in slots.values() for e in x}:
            first = next(m for m in sorted(slots) if any(e["user"] == u for e in slots[m])); shop.set_clock(at(first)); session(u).login()
        shift = lambda e: e["user"]; t = time.time(); n = 0
        with ThreadPoolExecutor(3) as pool:
            for m in sorted(slots):
                shop.set_clock(at(m) + timedelta(seconds=2))
                def go(e):
                    S = session(e["user"])
                    for again in (0, 1):
                        try:
                            (keeper_event if e["who"] == "K" else till_event)(S, e); return 0
                        except Refused as x:
                            out = "signed out" in str(x) or "login_required" in str(x)
                            if not out:
                                with lock: open(f"{HERE}/results/refused-{name}.txt", "a").write(f"{e['at']} {e['key']} {e['type']}: {str(x)[:300]}\n")
                            for tidy in (0, 1):   # leave an empty page behind, signing in again when the shop signed the user out
                                try:
                                    if e["who"] == "K": S.post("/receivings/cancelReceiving")
                                    else: S.post("/sales/cancel"); S.post("/sales/changeMode", {"mode": "sale"})
                                    break
                                except Refused: S.login()
                            if not again and (out or "HTTP 500 at /sales/add:" in str(x)): continue   # nothing was saved yet, so scan again
                            return 1
                bad = sum(pool.map(go, slots[m])); fails += bad; n += len(slots[m])
                if fails > 40: sys.exit("Too many refusals, stopped. See results/refused.")
        print(f"day {d + 1}: {n} events, {round(time.time() - t)} s, refused so far {fails}", flush=True)
    print("requests", sum(s.requests for s in sessions.values()), "seconds", round(time.time() - t0))

if __name__ == "__main__":
    os.makedirs(f"{HERE}/results", exist_ok=True)
    {"import": do_import, "boxes": do_boxes}.get(sys.argv[1], lambda: do_days(int(sys.argv[2]), int(sys.argv[3])))()
