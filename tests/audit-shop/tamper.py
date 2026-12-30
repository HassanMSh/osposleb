"""Shows that the comparison finds errors: copies the finished month to the clean shop, changes a few amounts there and compares again.
Usage: python3 tamper.py    (replaces everything in the clean shop)"""
import json, random, shutil, subprocess, sys
from lib import HERE, Shop
main, s = Shop("main"), Shop("clean")
if main.db == s.db: sys.exit("The two shops have the same database (AUDIT_DB is set). Nothing was changed.")
subprocess.run(f"docker exec {main.db} sh -c 'mysqldump --single-transaction -uroot -p\"$MYSQL_ROOT_PASSWORD\" ospos' 2>/dev/null | docker exec -i {s.db} sh -c 'mysql -uroot -p\"$MYSQL_ROOT_PASSWORD\" ospos' 2>/dev/null", shell=True, check=True)
shutil.copy(f"{HERE}/data/journal-main.jsonl", f"{HERE}/data/journal-clean.jsonl")
def run():
    """Compares again and returns what differs."""
    subprocess.run(["python3", f"{HERE}/compare1.py", "clean"], stdout=subprocess.DEVNULL, check=True); return {(k, str(d["key"])): d.get("shop") for k, v in json.load(open(f"{HERE}/results/clean-differences.json")).items() for d in v}
before = run(); R = random.Random(5); j = [json.loads(l) for l in open(f"{HERE}/data/journal-main.jsonl")]
sales = R.sample([x["sale_id"] for x in j if x["type"] == "sale"], 5); recv = R.choice([x["receiving_id"] for x in j if x["type"] == "receive"]); ex = R.choice([x["key"] for x in j if x["type"] == "expense"]); item = s.one("SELECT item_id FROM ospos_items ORDER BY item_id LIMIT 1 OFFSET 1234"); code = s.one(f"SELECT item_number FROM ospos_items WHERE item_id={item}")
# What is changed, the SQL, and the difference that must then be reported.
edits = [("one cent on a payment", f"UPDATE ospos_sales_payments SET payment_amount=payment_amount+0.01 WHERE sale_id={sales[0]}", "sale: dollars", f"(POS {sales[0]})"), ("1,000 LL on a sale", f"UPDATE ospos_sales SET lbp_total=lbp_total+1000 WHERE sale_id={sales[1]}", "sale: pounds", f"(POS {sales[1]})"), ("one cent of VAT", f"UPDATE ospos_sales_taxes SET sale_tax_amount=sale_tax_amount+0.01 WHERE sale_id={sales[2]} ORDER BY tax_rate DESC LIMIT 1", "sale: VAT", f"(POS {sales[2]})"),
         ("one cent on a wholesale price", f"UPDATE ospos_sales_items SET item_cost_price=item_cost_price+0.01 WHERE sale_id={sales[3]} LIMIT 1", "sale: cost of goods", f"(POS {sales[3]})"), ("a sale moved to the next day", f"UPDATE ospos_sales SET sale_time=DATE_ADD(sale_time, INTERVAL 1 DAY) WHERE sale_id={sales[4]}", "sale: day", f"(POS {sales[4]})"), ("one piece on a delivery", f"UPDATE ospos_receivings_items SET quantity_purchased=quantity_purchased+1 WHERE receiving_id={recv} LIMIT 1", ": pieces", f"(RECV {recv})"),
         ("ten cents on an expense", f"UPDATE ospos_expenses SET amount=amount+0.10 WHERE description='{ex}'", "expense: amount", ex), ("one piece of stock", f"UPDATE ospos_item_quantities SET quantity=quantity-1 WHERE item_id={item}", "stock: pieces", code)]
missed = 0
for n, q, want, where in edits:
    s.sql(q); after = run(); new = [k for k in after.keys() | before.keys() if before.get(k) != after.get(k)]; before = after; ok = any(want in a and where in b for a, b in new); missed += not ok; print("found " if ok else "MISSED", n, "->", "; ".join(f"{a}: {b}" for a, b in sorted(new))[:160])
sys.exit(missed > 0)
