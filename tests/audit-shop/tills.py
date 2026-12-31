"""Can tills that finish at the same moment stop each other? Runs on a THROWAWAY shop from tools/ospos-test.sh, never on a shop with real data.

Usage: python3 tills.py <issue project, such as 579> [--seconds 60] [--deliveries]
Four accounts sell and return the same 12 items in a different order and press Complete together. With --deliveries a fifth account
receives the same items at a new price at the same moment, with the average cost switched on.
Then every sale, payment and stock movement is added up from the database. Exit code 1 when a sale was refused or a sum is wrong.
"""
import argparse, os, random, re, subprocess, sys, threading, time
from collections import Counter
from decimal import Decimal

ask = argparse.ArgumentParser(); ask.add_argument("project"); ask.add_argument("--seconds", type=int, default=60)
ask.add_argument("--deliveries", action="store_true"); ask.add_argument("--seed", type=int, default=1); arg = ask.parse_args()
project = f"ospos{arg.project}"; APP, DB = f"{project}_ospos_1", f"{project}_mysql_1"


def docker(*words):
    """Runs one docker command and returns its text."""
    return subprocess.run(["docker", *words], capture_output=True, text=True, check=True).stdout.strip()


for box in (APP, DB):
    if docker("inspect", "--format", '{{ index .Config.Labels "osposleb.test-project" }}', box) != project: sys.exit(f"{box} is not a throwaway test shop.")
os.environ.update(AUDIT_APP=APP, AUDIT_DB=DB, AUDIT_PORT=docker("port", APP, "80").splitlines()[0].rsplit(":", 1)[1])
from lib import Refused, Session, Shop

shop = Shop(); TILLS = ["admin", "manager1", "cashier1", "cashier2"]; KEEPER = "stock1"
text = lambda page: re.sub(r"\s+", " ", re.sub(r"<script.*?</script>|<[^>]+>", " ", page, flags=re.S)).strip()


def prepare():
    """Gives the accounts what they need, makes 12 items and logs every deadlock."""
    shop.sql("""SET GLOBAL innodb_print_all_deadlocks=ON;
        INSERT IGNORE INTO ospos_grants (permission_id,person_id,menu_group) SELECT p.permission_id,e.person_id,'home' FROM ospos_permissions p JOIN ospos_employees e
          WHERE e.username IN ('admin','manager1','cashier1','cashier2') AND p.permission_id IN ('sales_return_items','sales_return_no_receipt');""")
    for n in range(12 - int(shop.one("SELECT COUNT(*) FROM ospos_items WHERE deleted=0"))):
        shop.sql(f"INSERT INTO ospos_items (name,category,item_number,description,cost_price,unit_price,allow_alt_description,is_serialized) VALUES ('Till test {n}','Test','99900{n:04d}','',1,{n + 2},0,0);"
                 "INSERT INTO ospos_item_quantities (item_id,location_id,quantity) VALUES (LAST_INSERT_ID(),1,0);")
    if arg.deliveries: shop.sql("UPDATE ospos_app_config SET value='1' WHERE `key`='receiving_calculate_average_price'")
    docker("exec", APP, "php", "spark", "cache:clear")
    return shop.sql("SELECT item_id,item_number FROM ospos_items WHERE deleted=0 ORDER BY item_id LIMIT 12")


def check(page):
    """Stops when the page shows a refusal."""
    m = re.search(r'<div[^>]*class="[^"]*alert-danger[^>]*>(.*?)</div>', page, re.S)
    if m and text(m[1]): raise Refused(text(m[1])[:200])
    return page


def sell(S, rng, last):
    """Fills a cart with a sale, a return without a receipt or a return of the account's last receipt. Returns the page, the lines and the kind."""
    kind = rng.choices(["sale", "loose", "receipt"], [5, 4, 1])[0]
    if kind == "receipt" and not last: kind = "sale"
    if kind != "sale": check(S.post("/sales/changeMode", {"mode": "return"}))
    if kind == "receipt":
        sale_id, lines = last.pop()
        return check(S.post("/sales/add", {"item": f"POS {sale_id}"})), {i: -q for i, q in lines.items()}, kind
    picked = rng.sample(items, rng.choice([1, 1, 2, 4, 6]))
    for item_id, code in picked: page = check(S.post("/sales/add", {"item": code}))
    return page, {int(i): 1 if kind == "sale" else -1 for i, _ in picked}, kind


def finish(S, page):
    """Pays the amount the till asks for and returns the receipt number and the amount."""
    due = re.search(r'value="([^"]*)"', re.search(r'<input[^>]*name="amount_tendered"[^>]*>', page)[0])[1]
    page = S.post("/sales/addPaymentAndComplete", {"amount_tendered": due}); m = re.search(r'id="sale_id">[^<]*?(\d+)\s*</div>', page)
    if not m: check(page); raise Refused("no receipt: " + text(page)[:200])
    return int(m[1])


def deliver(S, rng):
    """Fills a delivery of one or three items at a new price."""
    S.post("/receivings/changeMode", {"mode": "receive"}); picked = rng.sample(items, rng.choice([1, 1, 3]))
    for item_id, code in picked: check(S.post("/receivings/add", {"item": code}))
    for n, (item_id, code) in enumerate(picked, 1):
        check(S.post(f"/receivings/editItem/{n}", {"item_id": item_id, "price": f"{rng.randint(100, 900) / 100:.2f}", "quantity": 1, "free_quantity": 0, "discount": 0, "discount_type": 0, "receiving_quantity": 1,
              "description": "", "serialnumber": "", "pack_unit": "", "price_unit": "piece", "currency": "USD"}))
    return {int(i): 1 for i, _ in picked}


def work(user, number):
    """One account: fill, wait for the others, finish, again."""
    S = Session(shop, user).login(); rng = random.Random(arg.seed * 100 + number); last = []
    S.post("/receivings/cancelReceiving" if user == KEEPER else "/sales/cancel")
    while True:
        gate.wait()
        if time.time() > end: return
        page = lines = None; kind = "delivery"; problem = None
        try:
            if user == KEEPER: lines = deliver(S, rng)
            else: page, lines, kind = sell(S, rng, last)
        except (Refused, TypeError) as x: problem = f"filling: {x}"
        gate.wait()
        try:
            if problem: raise Refused(problem)
            if user == KEEPER:
                page = S.post("/receivings/complete", {"payment_type": "Cash", "amount_tendered": ""}); m = re.search(r'id="sale_id">[^<]*?RECV (\d+)', page)
                if not m: check(page); raise Refused("no delivery: " + text(page)[:200])
                saved = int(m[1])
            else: saved = finish(S, page)
            with lock: done.append((kind, saved, lines))
            if kind == "sale": last[:] = [(saved, lines)]
        except Refused as x:
            with lock: refused.append((user, kind, str(x)))
            S.post("/receivings/cancelReceiving" if user == KEEPER else "/sales/cancel")
        if user != KEEPER: S.post("/sales/changeMode", {"mode": "sale"})


def compare():
    """Adds up the saved rows and returns every difference with what the tills were told."""
    wrong = []; sales = {i: (k, l) for k, i, l in done if k != "delivery"}; deliveries = {i: l for k, i, l in done if k == "delivery"}
    if len(sales) + len(deliveries) != len(done): wrong.append("a receipt number was given twice")
    for table, key, first, known in (("sales", "sale_id", first_sale, sales), ("receivings", "receiving_id", first_delivery, deliveries)):
        found = {int(r[0]) for r in shop.sql(f"SELECT {key} FROM ospos_{table} WHERE {key}>{first}")}
        if found != set(known): wrong.append(f"{table}: saved without a receipt {sorted(found - set(known))}, receipt without a record {sorted(set(known) - found)}")
        rows = {}; moves = {}; word = "POS" if table == "sales" else "RECV"; sign = -1 if table == "sales" else 1
        for r in shop.sql(f"SELECT {key},item_id,quantity_purchased FROM ospos_{table}_items WHERE {key}>{first}"): rows.setdefault(int(r[0]), []).append((int(r[1]), Decimal(r[2])))
        for r in shop.sql(f"SELECT SUBSTRING_INDEX(trans_comment,' ',-1),trans_items,trans_inventory FROM ospos_inventory WHERE trans_id>{first_move} AND trans_comment LIKE '{word} %'"): moves.setdefault(int(r[0]), []).append((int(r[1]), Decimal(r[2])))
        if set(moves) | set(rows) != set(known): wrong.append(f"{table}: lines or stock movements of an unknown number {sorted((set(moves) | set(rows)) - set(known))}")
        for number, value in known.items():
            lines = value[1] if table == "sales" else value; want = sorted((i, Decimal(q)) for i, q in lines.items())
            if sorted(rows.get(number, [])) != want: wrong.append(f"{word} {number}: lines {rows.get(number)} instead of {want}")
            if sorted(moves.get(number, [])) != sorted((i, sign * q) for i, q in want): wrong.append(f"{word} {number}: stock movements {moves.get(number)}")
    for r in shop.sql(f"SELECT sale_id,item_id,item_unit_price FROM ospos_sales_items WHERE sale_id>{first_sale}"):
        if Decimal(r[2]) != prices[int(r[1])]: wrong.append(f"POS {r[0]}: item {r[1]} sold at {r[2]}, its price is {prices[int(r[1])]}")
    # A payment covers the lines plus the VAT that was added on top. Every sale has exactly one payment row, as the till sent one.
    for r in shop.sql(f"SELECT s.sale_id,(SELECT COUNT(*) FROM ospos_sales_payments p WHERE p.sale_id=s.sale_id AND p.cash_adjustment=0),(SELECT ROUND(SUM(payment_amount-cash_refund),2) FROM ospos_sales_payments p WHERE p.sale_id=s.sale_id),"
                      f"(SELECT ROUND(SUM(quantity_purchased*item_unit_price),2) FROM ospos_sales_items i WHERE i.sale_id=s.sale_id)+(SELECT COALESCE(SUM(sale_tax_amount),0) FROM ospos_sales_taxes t WHERE t.sale_id=s.sale_id AND t.tax_type=1) FROM ospos_sales s WHERE s.sale_id>{first_sale}"):
        if r[1] != "1" or "NULL" in r or abs(Decimal(r[2]) - Decimal(r[3])) >= Decimal("0.01"): wrong.append(f"POS {r[0]}: {r[1]} payments, paid {r[2]}, lines {r[3]}")
    moved = Counter()
    for kind, _, lines in done:
        for i, q in lines.items(): moved[i] += q if kind == "delivery" else -q
    now = {int(r[0]): Decimal(r[1]) for r in shop.sql(STOCK)}
    wrong += [f"item {i}: stock {now[i]}, expected {stock.get(i, 0) + moved[i]}" for i in now if now[i] != stock.get(i, 0) + moved[i]] + [f"item {i}: its stock row is gone" for i in (set(stock) | set(moved)) - set(now)]
    return wrong


STOCK = "SELECT item_id,quantity FROM ospos_item_quantities WHERE location_id=1"


def deadlocks():
    """Counts the deadlocks in the database log. The server's own counter misses some that happen together."""
    r = subprocess.run(["docker", "logs", DB], capture_output=True); return (r.stdout + r.stderr).count(b"Transactions deadlock detected")


items = prepare(); prices = {int(r[0]): Decimal(r[1]) for r in shop.sql("SELECT item_id,unit_price FROM ospos_items")}; stock = {int(r[0]): Decimal(r[1]) for r in shop.sql(STOCK)}
first_sale, first_delivery, first_move = (int(shop.one(f"SELECT COALESCE(MAX({k}),0) FROM ospos_{t}")) for k, t in (("sale_id", "sales"), ("receiving_id", "receivings"), ("trans_id", "inventory")))
before = deadlocks(); users = TILLS + ([KEEPER] if arg.deliveries else []); done, refused, lock = [], [], threading.Lock()
gate = threading.Barrier(len(users), timeout=120); end = time.time() + arg.seconds
threads = [threading.Thread(target=work, args=(u, n)) for n, u in enumerate(users)]; [t.start() for t in threads]; [t.join() for t in threads]
kinds = Counter(k for k, _, _ in done); wrong = compare(); dead = deadlocks() - before
print(f"finished {len(done)} {dict(kinds)}, refused {len(refused)}, database deadlocks {dead}, wrong sums {len(wrong)}")
for (kind, reason), n in Counter((k, r) for _, k, r in refused).most_common(8): print(f"  refused {n} x {kind}: {reason}")
for line in wrong[:10]: print("  WRONG", line)
sys.exit(1 if refused or wrong or dead or gate.broken or not done else 0)
