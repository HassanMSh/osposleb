"""Runs isolated register and receiving traffic, then checks saved shop data."""
import argparse
import json
import multiprocessing
import os
import random
import re
import resource
import statistics
import subprocess
import threading
import time
from collections import Counter, defaultdict
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path
from zoneinfo import ZoneInfo

from common import RESULTS, data_size, load_note, now, write_json
import common


def get_shop():
    """Builds the audit SQL client from the validated performance target."""
    config = common.target()
    audit = str(Path(__file__).resolve().parent.parent / "audit-shop")
    if audit not in os.sys.path:
        os.sys.path.insert(0, audit)
    from lib import Shop
    instance = Shop("main")
    instance.app, instance.db, instance.port = config["app"], config["db"], int(config["port"])
    return instance


def percentile(values, percent):
    """Returns a nearest-rank percentile from request times."""
    ordered = sorted(values)
    return ordered[max(0, min(len(ordered) - 1, (len(ordered) * percent + 99) // 100 - 1))] if ordered else None


def due_amount(page):
    """Reads the amount the register shows in its tender field."""
    field = re.search(r'<input[^>]*name="amount_tendered"[^>]*>', page)
    if not field:
        raise RuntimeError("register page has no amount_tendered field")
    value = re.search(r'value="([^"]*)"', field[0])
    if not value:
        raise RuntimeError("register page has no tender amount")
    return value[1].replace(",", "")


def line_price(page, line_number):
    """Reads the price the register sent for a cart line before editing it."""
    field = re.search(rf'<input[^>]*name="price"[^>]*form="cart_{line_number}"[^>]*>', page)
    if not field:
        field = re.search(rf'<input[^>]*form="cart_{line_number}"[^>]*name="price"[^>]*>', page)
    value = re.search(r'value="([^"]*)"', field[0]) if field else None
    return value[1] if value else "0"


def receipt_id(page, delivery=False):
    """Reads the receipt or receiving number displayed by the app."""
    pattern = r'id="sale_id">[^<]*?RECV (\d+)' if delivery else r'id="sale_id">[^<]*?(\d+)\s*</div>'
    match = re.search(pattern, page)
    return int(match[1]) if match else None


def load_items(database):
    """Reads usable barcodes, unit prices and current stock before traffic starts."""
    rows = database.sql("SELECT i.item_id,i.item_number,i.unit_price,COALESCE(q.quantity,0) FROM ospos_items i LEFT JOIN ospos_item_quantities q ON q.item_id=i.item_id AND q.location_id=1 WHERE i.deleted=0 AND i.item_number<>'' ORDER BY i.item_id")
    items = []
    for row in rows:
        if len(row) == 4 and row[1] and row[1] != "NULL":
            items.append({"id": int(row[0]), "barcode": row[1], "price": float(row[2]), "stock": float(row[3])})
    if not items:
        raise RuntimeError("no usable item barcodes found; seed items first")
    return items


def basket_items(items, rng, spread=False, count=None):
    """Selects 80 percent of basket scans from a fixed popular five percent."""
    count = count or rng.randint(4, 12)
    if spread:
        return rng.sample(items, min(count, len(items)))
    popular = items[:max(1, (len(items) + 19) // 20)]
    ordinary = items[len(popular):] or popular
    hot_count = min(count, round(count * .8))
    return [rng.choice(popular) for _ in range(hot_count)] + [rng.choice(ordinary) for _ in range(count - hot_count)]


def cart_snapshot(page):
    """Reads cart line quantities from a till response when its markup exposes them."""
    result = {}
    for tag in re.findall(r'<input[^>]*>', page):
        form, value = re.search(r'form="cart_(\d+)"', tag), re.search(r'value="([^"]*)"', tag)
        if 'name="quantity"' in tag and form and value:
            result[int(form[1])] = float(value[1].replace(",", ""))
    return result


def request(session, method, path, fields, kind, records, require_receipt=False):
    """Makes one request and records exactly one successful sample or failure."""
    started_at = datetime.now(timezone.utc).isoformat()
    started = time.perf_counter()
    status, headers, body = 0, {}, ""
    failure = None
    try:
        status, headers, body = common.once(session, method, path, fields, ajax=True, timeout=180)
        text = body.decode("utf8", "replace") if isinstance(body, bytes) else str(body)
        if 300 <= status < 400 or common.refused(status, text):
            reason = common.shown_reason(status, text)
            failure = {"status": status, "reason": reason, "seconds": time.perf_counter() - started}
        elif require_receipt and not receipt_id(text, delivery=kind == "delivery finish"):
            failure = {"status": status, "reason": "missing positive receipt ID", "seconds": time.perf_counter() - started}
        body = text
    except Exception as issue:
        failure = {"status": "error", "reason": str(issue)[:180], "seconds": time.perf_counter() - started}
        body = ""
        print(f"REQUEST FAILED: {kind}: {failure['reason']}", flush=True)
    elapsed = time.perf_counter() - started
    records.append({"name": kind, "kind": kind, "start": started_at,
                    "samples": [] if failure else [elapsed], "attempts": 1,
                    "failures": [failure] if failure else [],
                    "bytes": len(body.encode("utf8")) if not failure else 0,
                    "ended_mono": time.perf_counter()})
    if failure:
        raise RuntimeError(failure["reason"])
    return body


def displayed_sale_money(page):
    """Reads VAT and LBP totals from register markup without depending on labels."""
    table = re.search(r'<table[^>]*id="sale_totals"[^>]*>(.*?)</table>', page, re.S)
    pounds = re.search(r'data-change-helper-pounds-total="(\d+)"', page)
    if not table or not pounds:
        raise RuntimeError("register page is missing sale totals or LBP total")
    rows = re.findall(r'<th[^>]*>\s*[\d.]+%\s+[^<]*</th>\s*<th[^>]*>(.*?)</th>', table[1], re.S)
    vat_amounts = []
    for row in rows:
        amount = re.search(r'-?[\d,]+\.\d+', re.sub(r"<[^>]*>", "", row))
        if not amount:
            raise RuntimeError("register page has a VAT row with no readable amount")
        vat_amounts.append(Decimal(amount[0].replace(",", "")))
    return {"lbp_total": int(pounds[1]), "vat_amounts": sorted(vat_amounts)}


def auxiliary_report_path(kind, end_date):
    """Builds the date range and endpoint for one auxiliary report workload."""
    start_date = end_date - timedelta(days=364) if kind == "year-summary" else end_date
    name = "summary_items" if kind == "year-summary" else "detailed_sales"
    path = f"/reports/{name}/{start_date:%Y-%m-%d}/{end_date:%Y-%m-%d}/complete/all"
    return name, path


def traffic_duration(seconds, run_start, records):
    """Includes the last in-flight request while excluding any shopper pause."""
    return max(seconds, max((row["ended_mono"] - run_start for row in records if row.get("attempts")), default=0.0))


def script_error(records, kind, issue):
    """Adds one non-measurement exception record and prints its cause."""
    message = str(issue)[:180]
    if not any(row.get("script_error") == message for row in records):
        records.append({"name": kind, "kind": kind, "start": datetime.now(timezone.utc).isoformat(), "samples": [], "attempts": 0, "failures": [], "bytes": 0, "script_error": message})
        print(f"SCRIPT ERROR: {kind}: {message}".upper(), flush=True)


def register_worker(register, port, items, seconds, pause, spread, ready, start_event, output):
    """Signs in one cashier before the start and makes measured sale baskets."""
    import random
    from lib import Session
    target = get_shop()
    session = Session(target, f"reg{register}")
    records, expected, unknown_finishes = [], [], []
    rng = random.Random(register * 137 + time.time_ns())
    try:
        session.login()
        ready.put({"register": register, "ready": True})
        start_event.wait()
        deadline = time.monotonic() + seconds
        while time.monotonic() < deadline:
            chosen = basket_items(items, rng, spread)
            lines = []
            last_page = ""
            try:
                last_page = request(session, "GET", "/sales", None, "register open", records)
            except Exception:
                session = Session(target, f"reg{register}").login()
                continue
            for item in chosen:
                before = cart_snapshot(last_page)
                try:
                    next_page = request(session, "POST", "/sales/add", {"item": item["barcode"]}, "scan", records)
                    after = cart_snapshot(next_page)
                    if sum(after.values()) != sum(before.values()) + 1:
                        last = records[-1]
                        last["failures"] = [{"status": 200, "reason": "the scan did not add one piece", "seconds": last["samples"][0]}]
                        last["samples"] = []
                        raise RuntimeError("scan did not add one piece")
                    last_page = next_page
                except Exception:
                    session = Session(target, f"reg{register}").login()
                    lines = []
                    break
                lines.append({"item_id": item["id"], "quantity": 1, "price": float(item["price"]), "discount": 0.0})
                if pause == "real":
                    time.sleep(rng.uniform(1, 2.5))
            if not lines:
                continue
            grouped_lines = {}
            for line in lines:
                key = line["item_id"]
                grouped_lines.setdefault(key, {**line, "quantity": 0})["quantity"] += 1
            lines = list(grouped_lines.values())
            if rng.random() < 0.28 and lines:
                line_no = rng.randrange(len(lines)) + 1
                quantity = rng.randint(2, 4)
                fields = {"quantity": str(quantity), "discount": "0", "discount_type": "0", "location": "1", "description": "", "serialnumber": "", "price": line_price(last_page, line_no)}
                try:
                    last_page = request(session, "POST", f"/sales/editItem/{line_no}", fields, "quantity", records)
                except Exception:
                    session = Session(target, f"reg{register}").login()
                    continue
                lines[line_no - 1]["quantity"] = quantity
            amount = due_amount(last_page)
            money = displayed_sale_money(last_page)
            finished_at = datetime.now(timezone.utc).isoformat()
            try:
                page = request(session, "POST", "/sales/addPaymentAndComplete", {"amount_tendered": amount}, "finish", records, require_receipt=True)
                sale_id = receipt_id(page)
                expected.append({"sale_id": sale_id, "register": register, "lines": lines, "due": amount, "time": finished_at, "status": "receipt returned", **money})
            except Exception as issue:
                # Do not retry a finish: the transaction may already have committed.
                unknown_finishes.append({"lines": lines, "due": amount, "time": finished_at, "status": "answer lost", "error": str(issue)[:180], **money})
                try:
                    session = Session(target, f"reg{register}")
                    session.login()
                except Exception as cleanup:
                    print(f"SCRIPT ERROR: cart cleanup after finish: {cleanup}".upper(), flush=True)
                    raise
            if pause == "real":
                time.sleep(rng.uniform(15, 40))
        output.put({"register": register, "records": records, "expected": expected, "unknown_finishes": unknown_finishes, "error": ""})
    except Exception as issue:
        script_error(records, "register", issue)
        ready.put({"register": register, "ready": False, "error": str(issue)[:200]})
        output.put({"register": register, "records": records, "expected": expected, "unknown_finishes": unknown_finishes, "error": str(issue)[:300]})


def receiving_worker(number, port, items, seconds, pause, spread, ready, start_event, output):
    """Signs in one keeper before the start and receives 25-line deliveries."""
    from lib import Session
    target = get_shop()
    session = Session(target, f"keeper{number}")
    records, deliveries, unknown_deliveries = [], [], []
    rng = random.Random(5100 + number + time.time_ns())
    try:
        session.login()
        ready.put({"receiver": number, "ready": True})
        start_event.wait()
        deadline = time.monotonic() + seconds
        while time.monotonic() < deadline:
            try:
                request(session, "POST", "/receivings/changeMode", {"mode": "receive"}, "delivery mode", records)
            except Exception:
                session = Session(target, f"keeper{number}").login()
                continue
            lines = []
            failed = False
            for item in basket_items(items, rng, spread, 25):
                try:
                    request(session, "POST", "/receivings/add", {"item": item["barcode"]}, "delivery scan", records)
                except Exception:
                    session = Session(target, f"keeper{number}").login()
                    failed = True
                    break
                same = next((line for line in lines if line["item_id"] == item["id"]), None)
                if same: same["quantity"] += 1
                else: lines.append({"item_id": item["id"], "quantity": 1})
            if failed:
                continue
            finished_at = datetime.now(timezone.utc).isoformat()
            try:
                page = request(session, "POST", "/receivings/complete", {"payment_type": "Cash", "amount_tendered": ""}, "delivery finish", records, require_receipt=True)
                receiving_id = receipt_id(page, True)
                if receiving_id is None:
                    raise RuntimeError("delivery response had no receiving number")
                deliveries.append({"receiving_id": receiving_id, "receiver": number, "time": finished_at, "lines": lines})
            except Exception as issue:
                unknown_deliveries.append({"receiver": number, "lines": lines, "time": finished_at, "status": "answer lost", "error": str(issue)[:180]})
                try:
                    session = Session(target, f"keeper{number}")
                    session.login()
                except Exception as cleanup:
                    print(f"SCRIPT ERROR: delivery cleanup: {cleanup}".upper(), flush=True)
                    raise
        output.put({"receiver": number, "records": records, "deliveries": deliveries, "unknown_deliveries": unknown_deliveries, "error": ""})
    except Exception as issue:
        script_error(records, "receiver", issue)
        ready.put({"receiver": number, "ready": False, "error": str(issue)[:200]})
        output.put({"receiver": number, "records": records, "deliveries": deliveries, "unknown_deliveries": unknown_deliveries, "error": str(issue)[:300]})


def auxiliary_worker(kind, port, minutes, start_event, ready, output):
    """Runs a pre-authenticated auxiliary workload continuously during register traffic."""
    from lib import Session
    target = get_shop()
    target.port = port
    records = []
    session = Session(target, "owner").login() if kind in ("year-summary", "detail-day") else None
    ready.put({"auxiliary": kind, "ready": True})
    start_event.wait()
    started = time.monotonic()
    deadline = started + minutes * 60
    if kind in ("year-summary", "detail-day"):
        end = target.one("SELECT DATE(MAX(sale_time)) FROM ospos_sales WHERE sale_status=0")
        if not end:
            output.put({"auxiliary": kind, "records": records, "error": "no completed sales for report dates"})
            return
        end_date = datetime.strptime(end, "%Y-%m-%d").date()
        while time.monotonic() < deadline:
            _, path = auxiliary_report_path(kind, end_date)
            try:
                request(session, "GET", path, None, "report", records)
            except Exception:
                session = Session(target, "owner").login()
    else:
        database = target.db
        ready.put({"auxiliary": kind, "ready": True})
        command = ["docker", "exec", database, "bash", "-c", "set -o pipefail; mariadb-dump -uroot -ppointofsale --single-transaction --routines --triggers --default-character-set=utf8mb4 ospos | tee /dev/null | wc -c"]
        while time.monotonic() < deadline:
            started_at = datetime.now(timezone.utc).isoformat()
            started = time.perf_counter()
            completed = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=180, text=True)
            duration = time.perf_counter() - started
            fail = {"status": completed.returncode, "reason": completed.stderr[-180:] or "backup failed", "seconds": duration} if completed.returncode else None
            records.append({"name": "backup_dump", "kind": "bulk", "start": started_at, "samples": [] if fail else [duration], "attempts": 1, "failures": [fail] if fail else [], "bytes": int(completed.stdout.strip() or 0) if not fail else 0, "ended_mono": time.perf_counter()})
            if completed.returncode:
                break
    output.put({"auxiliary": kind, "records": records, "auxiliary_elapsed_seconds": max(0, time.monotonic() - started), "error": ""})


def line_rows(rows):
    """Groups database item rows into sorted plain item and quantity tuples."""
    grouped = defaultdict(list)
    for document_id, item_id, quantity in rows:
        grouped[int(document_id)].append((int(item_id), round(float(quantity), 3)))
    return {key: sorted(value) for key, value in grouped.items()}


def read_reconcile(database, workers, baseline_stock, baseline_sale_id, baseline_receive_id):
    """Reads all receipts, lines, payments, stock and inventory with bounded set queries."""
    expected = [sale for result in workers for sale in result.get("expected", [])]
    deliveries = [row for result in workers for row in result.get("deliveries", [])]
    unknown_sales = [(int(result["register"]), sale) for result in workers for sale in result.get("unknown_finishes", []) if "register" in result]
    unknown_deliveries = [delivery for result in workers for delivery in result.get("unknown_deliveries", [])]
    item_ids = ",".join(map(str, baseline_stock)) or "0"
    sale_ids = sorted({int(row["sale_id"]) for row in expected})
    receive_ids = sorted({int(row["receiving_id"]) for row in deliveries})
    ids_sql = lambda values: ",".join(map(str, values)) or "0"
    employees = {int(row[0][3:]): int(row[1]) for row in database.sql("SELECT username,person_id FROM ospos_employees WHERE username REGEXP '^reg([1-9]|1[0-6])$'")}
    sales = database.sql(f"SELECT sale_id,employee_id,sale_time FROM ospos_sales WHERE sale_id>{int(baseline_sale_id)} AND sale_status=0 AND employee_id IN ({ids_sql(employees.values())})") if employees else []
    new_ids = [int(row[0]) for row in sales]
    receive_docs = database.sql(f"SELECT receiving_id,employee_id,receiving_time FROM ospos_receivings WHERE receiving_id>{int(baseline_receive_id)}")
    new_receives = [int(row[0]) for row in receive_docs]
    receive_owners = {int(row[0]): (int(row[1]), str(row[2])) for row in receive_docs}
    keepers = {int(row[0][6:]): int(row[1]) for row in database.sql("SELECT username,person_id FROM ospos_employees WHERE username REGEXP '^keeper[1-4]$'")}
    sale_line_rows = database.sql(f"SELECT sale_id,item_id,quantity_purchased,item_unit_price,discount FROM ospos_sales_items WHERE sale_id IN ({ids_sql(sorted(set(sale_ids + new_ids)))})")
    sale_lines = line_rows([row[:3] for row in sale_line_rows])
    sale_money_lines = defaultdict(list)
    for sid, item_id, quantity, price, discount in sale_line_rows:
        sale_money_lines[int(sid)].append((int(item_id), float(quantity), float(price), float(discount)))
    payments = defaultdict(float)
    for sale_id, amount in database.sql(f"SELECT sale_id,SUM(payment_amount) FROM ospos_sales_payments WHERE sale_id IN ({ids_sql(sorted(set(sale_ids + new_ids)))}) GROUP BY sale_id"):
        payments[int(sale_id)] = float(amount or 0)
    taxes = defaultdict(float)   # VAT added on top of the prices, plus every cent by which a saved VAT row is wrong
    for sale_id, amount in database.sql(f"SELECT sale_id,SUM(IF(tax_type=1,sale_tax_amount,0))+SUM(GREATEST(0,ABS(sale_tax_amount-sale_tax_basis*tax_rate/IF(tax_type=1,100,100+tax_rate))-0.011)) FROM ospos_sales_taxes WHERE sale_id IN ({ids_sql(sorted(set(sale_ids + new_ids)))}) GROUP BY sale_id"):
        taxes[int(sale_id)] = float(amount or 0)
    saved_lbp = {str(sale_id): str(amount) for sale_id, amount in database.sql(f"SELECT sale_id,lbp_total FROM ospos_sales WHERE sale_id IN ({ids_sql(new_ids)})")}
    saved_vat = defaultdict(list)
    for sale_id, amount in database.sql(f"SELECT sale_id,sale_tax_amount FROM ospos_sales_taxes WHERE sale_id IN ({ids_sql(new_ids)})"):
        saved_vat[str(sale_id)].append(Decimal(str(amount)))
    sale_counts = Counter(int(row[0]) for row in database.sql(f"SELECT sale_id FROM ospos_sales WHERE sale_id IN ({ids_sql(sale_ids)}) AND sale_status=0"))
    receive_counts = Counter(int(row[0]) for row in database.sql(f"SELECT receiving_id FROM ospos_receivings WHERE receiving_id IN ({ids_sql(receive_ids)})"))
    receive_lines = line_rows(database.sql(f"SELECT receiving_id,item_id,quantity_purchased FROM ospos_receivings_items WHERE receiving_id IN ({ids_sql(sorted(set(receive_ids + new_receives)))})"))
    sold_quantity = {int(row[0]): float(row[1] or 0) for row in database.sql(f"SELECT item_id,SUM(quantity_purchased) FROM ospos_sales_items WHERE sale_id IN ({ids_sql(new_ids)}) GROUP BY item_id")}
    received_quantity = {int(row[0]): float(row[1] or 0) for row in database.sql(f"SELECT item_id,SUM(quantity_purchased) FROM ospos_receivings_items WHERE receiving_id IN ({ids_sql(new_receives)}) GROUP BY item_id")}
    after_stock = {int(row[0]): float(row[1] or 0) for row in database.sql(f"SELECT item_id,COALESCE(quantity,0) FROM ospos_item_quantities WHERE location_id=1 AND item_id IN ({item_ids})")}
    inventory = {int(row[0]): float(row[1] or 0) for row in database.sql(f"SELECT trans_items,SUM(trans_inventory) FROM ospos_inventory WHERE trans_location=1 AND trans_items IN ({item_ids}) GROUP BY trans_items")}
    comments = [*(f"POS {sid}" for sid in new_ids), *(f"RECV {rid}" for rid in new_receives)]
    comment_sql = ",".join("'" + comment + "'" for comment in comments) or "''"
    movements = database.sql(f"SELECT trans_comment,trans_items,trans_inventory,trans_location FROM ospos_inventory WHERE trans_comment IN ({comment_sql})")
    return {"expected": expected, "deliveries": deliveries, "unknown_sales": unknown_sales, "unknown_deliveries": unknown_deliveries, "new_receives": new_receives, "receive_owners": receive_owners, "keepers": keepers, "sales": sales, "sale_lines": sale_lines, "sale_money_lines": sale_money_lines, "payments": payments, "taxes": taxes, "saved_lbp": saved_lbp, "saved_vat": saved_vat, "sale_counts": sale_counts, "receive_counts": receive_counts, "receive_lines": receive_lines, "sold_quantity": sold_quantity, "received_quantity": received_quantity, "baseline_stock": baseline_stock, "after_stock": after_stock, "inventory": inventory, "employees": employees, "movements": movements}


def compare_reconcile(data):
    """Compares plain rows with expected register actions and counts every discrepancy."""
    checks, delivery_checks, lost, wrong_rows = [], [], [], []
    expected_ids = {int(row["sale_id"]) for row in data["expected"]}
    candidates = {int(row[0]): int(row[1]) for row in data["sales"]}
    wrong_owner = []
    sales_by_id = {int(row[0]): (int(row[1]), str(row[2])) for row in data["sales"]}
    def saved_money_matches(sid, intent):
        """Checks the saved LBP total and complete VAT row amounts against intent."""
        key = str(sid)
        return (data.get("saved_lbp", {}).get(key) == str(intent["lbp_total"])
                and sorted(data.get("saved_vat", {}).get(key, [])) == intent["vat_amounts"])
    for sale in data["expected"]:
        sid = int(sale["sale_id"]); wanted = sorted((int(line["item_id"]), round(float(line["quantity"]), 3)) for line in sale["lines"])
        actual = data["sale_lines"].get(sid, [])
        amount = str(sale.get("due", "0")).replace(",", "")
        amount_ok = round(data["payments"].get(sid, 0), 2) == round(float(amount), 2)
        expected_money = sorted((int(line["item_id"]), round(float(line["quantity"]), 3), round(float(line.get("price", 0)), 2), round(float(line.get("discount", 0)), 2)) for line in sale["lines"])
        actual_money = sorted((item, round(quantity, 3), round(price, 2), round(discount, 2)) for item, quantity, price, discount in data.get("sale_money_lines", {}).get(sid, []))
        lines_money_ok = actual_money == expected_money
        total_ok = round(sum(qty * price - discount for _, qty, price, discount in actual_money) + data.get("taxes", {}).get(sid, 0), 2) == round(float(amount), 2)
        owner_ok = sid in sales_by_id and int(sale.get("register", 0)) in data["employees"] and sales_by_id[sid][0] == data["employees"][int(sale["register"])]
        if not owner_ok: wrong_owner.append(sid)
        checks.append({"sale_id": sid, "exists_once": data["sale_counts"][sid] == 1, "lines_match": actual == wanted and lines_money_ok, "amount_match": amount_ok and total_ok and saved_money_matches(sid, sale), "owner_ok": owner_ok})
    for delivery in data["deliveries"]:
        rid = int(delivery["receiving_id"]); wanted = sorted((int(line["item_id"]), round(float(line["quantity"]), 3)) for line in delivery["lines"])
        owner = data.get("receive_owners", {}).get(rid)
        owner_ok = owner is None or owner[0] == data.get("keepers", {}).get(int(delivery.get("receiver", 0)))
        delivery_checks.append({"receiving_id": rid, "exists_once": data["receive_counts"][rid] == 1, "lines_match": data["receive_lines"].get(rid, []) == wanted, "owner_ok": owner_ok})
    ambiguous_receives = 0
    used_receives = {int(row["receiving_id"]) for row in data["deliveries"]}
    lost_deliveries = []
    for unknown in data.get("unknown_deliveries", []):
        wanted = sorted((int(line["item_id"]), round(float(line["quantity"]), 3)) for line in unknown["lines"])
        owner_id = data.get("keepers", {}).get(int(unknown.get("receiver", 0)))
        try: attempt_time = datetime.fromisoformat(unknown["time"]).replace(tzinfo=None)
        except (KeyError, ValueError): attempt_time = None
        matching = []
        for rid in data["new_receives"]:
            owner, saved_text = data.get("receive_owners", {}).get(rid, (None, ""))
            try: saved_time = datetime.fromisoformat(saved_text).replace(tzinfo=None)
            except ValueError: continue
            if rid not in used_receives and owner == owner_id and attempt_time and abs((saved_time-attempt_time).total_seconds()) <= 180 and data["receive_lines"].get(rid, []) == wanted:
                matching.append(rid)
        candidate = matching[0] if len(matching) == 1 else None
        ambiguous_receives += int(len(matching) > 1)
        if candidate is not None:
            used_receives.add(candidate)
            lost_deliveries.append({"receiving_id": candidate, "lines": wanted})
    ambiguous_sales = 0
    used_candidates = set(expected_ids)
    for register, unknown in data["unknown_sales"]:
        wanted = sorted((int(line["item_id"]), round(float(line["quantity"]), 3)) for line in unknown["lines"])
        emp = data["employees"].get(register)
        try:
            attempt_time = datetime.fromisoformat(unknown["time"]).replace(tzinfo=None)
        except (KeyError, ValueError):
            attempt_time = None
        def near_attempt(sid):
            """Restricts lost-answer matches to the worker's adjacent transaction window."""
            if attempt_time is None: return False
            try: saved = datetime.fromisoformat(sales_by_id[sid][1]).replace(tzinfo=None)
            except (KeyError, ValueError): return False
            return abs((saved - attempt_time).total_seconds()) <= 180
        due = round(float(str(unknown.get("due", "0")).replace(",", "")), 2)
        candidates_for_attempt = [sid for sid, owner in candidates.items() if owner == emp and sid not in used_candidates and data["sale_lines"].get(sid, []) == wanted and round(data["payments"].get(sid, 0), 2) == due and saved_money_matches(sid, unknown) and near_attempt(sid)]
        candidate = candidates_for_attempt[0] if len(candidates_for_attempt) == 1 else None
        ambiguous_sales += int(len(candidates_for_attempt) > 1)
        if candidate is not None:
            used_candidates.add(candidate); lost.append({"sale_id": candidate, "lines": wanted})
    wanted_delta = Counter()
    for sale in data["expected"]:
        for line in sale["lines"]: wanted_delta[int(line["item_id"])] -= float(line["quantity"])
    for delivery in data["deliveries"]:
        for line in delivery["lines"]: wanted_delta[int(line["item_id"])] += float(line["quantity"])
    for delivery in lost_deliveries:
        for item_id, quantity in delivery["lines"]: wanted_delta[item_id] += quantity
    for sale in lost:
        for item_id, quantity in sale["lines"]: wanted_delta[item_id] -= quantity
    stock_wrong, inventory_wrong = [], []
    wanted_moves, actual_moves = Counter(), Counter()
    for sale in data["expected"]:
        for line in sale["lines"]: wanted_moves[(f"POS {int(sale['sale_id'])}", int(line["item_id"]), 1)] -= float(line["quantity"])
    for delivery in data["deliveries"]:
        for line in delivery["lines"]: wanted_moves[(f"RECV {int(delivery['receiving_id'])}", int(line["item_id"]), 1)] += float(line["quantity"])
    for sale in lost:
        for item_id, quantity in sale["lines"]: wanted_moves[(f"POS {int(sale['sale_id'])}", int(item_id), 1)] -= float(quantity)
    for delivery in lost_deliveries:
        for item_id, quantity in delivery["lines"]: wanted_moves[(f"RECV {int(delivery['receiving_id'])}", int(item_id), 1)] += float(quantity)
    for comment, item_id, quantity, location in data.get("movements", []):
        actual_moves[(str(comment), int(item_id), int(location))] += float(quantity)
    for key in set(wanted_moves) | set(actual_moves):
        if round(wanted_moves[key], 3) != round(actual_moves[key], 3):
            inventory_wrong.append({"document": key[0], "item_id": key[1], "location": key[2], "expected": wanted_moves[key], "actual": actual_moves[key]})
    for item_id, before in data["baseline_stock"].items():
        after = data["after_stock"].get(item_id, 0); want = before + wanted_delta[item_id]
        if round(after, 3) != round(want, 3): stock_wrong.append({"item_id": item_id, "before": before, "expected": want, "actual": after})
        total = data["inventory"].get(item_id, 0)
        if round(total, 3) != round(after, 3): stock_wrong.append({"item_id": item_id, "inventory_sum": total, "quantity": after, "kind": "ledger total"})
    doubled = len(data["expected"]) - len(expected_ids)
    known = expected_ids | {row["sale_id"] for row in lost}
    untracked_sales = [sid for sid, employee in candidates.items() if sid not in known and sid not in used_candidates]
    known_receives = {int(row["receiving_id"]) for row in data["deliveries"]} | {int(row["receiving_id"]) for row in lost_deliveries}
    untracked_deliveries = [rid for rid in data["new_receives"] if rid not in known_receives]
    untracked = untracked_sales + untracked_deliveries
    wrong = sum(not row["exists_once"] or not row["lines_match"] or not row["amount_match"] or not row["owner_ok"] for row in checks) + sum(not row["exists_once"] or not row["lines_match"] or not row.get("owner_ok", True) for row in delivery_checks) + len(stock_wrong) + len(inventory_wrong)
    unresolved = max(0, len(data.get("unknown_sales", [])) + len(data.get("unknown_deliveries", [])) - len(lost) - len(lost_deliveries))
    not_saved = unresolved
    ambiguous = ambiguous_sales + ambiguous_receives
    details = {"receipt_checks": checks, "delivery_checks": delivery_checks, "stock_wrong": stock_wrong, "inventory_wrong": inventory_wrong, "wrong_owner": wrong_owner, "untracked_sales": untracked_sales, "untracked_deliveries": untracked_deliveries, "unmatched_finishes": not_saved}
    return {"lost": len([sid for sid in expected_ids if data["sale_counts"][sid] != 1]), "doubled": doubled, "wrong": wrong, "saved_answer_lost": len(lost) + len(lost_deliveries), "not_saved": not_saved, "ambiguous": max(0, ambiguous), "untracked": untracked, "details": details}


def reconcile(database, workers, baseline_stock, baseline_sale_id, baseline_receive_id):
    """Runs batched database reads and checks their plain data."""
    return compare_reconcile(read_reconcile(database, workers, baseline_stock, baseline_sale_id, baseline_receive_id))


def action_summaries(records):
    """Groups attempts while retaining failures and only successful timings."""
    groups = defaultdict(list)
    for row in records:
        groups[(row["name"], row["kind"])].append(row)
    summaries = []
    kind_map = {"delivery scan": "scan", "delivery finish": "finish", "quantity": "page", "delivery mode": "page", "cancel": "page", "detail-day": "report", "year-summary": "report"}
    for (name, original_kind), rows in sorted(groups.items()):
        kind = kind_map.get(original_kind, original_kind)
        times = [sample for row in rows for sample in row.get("samples", [])]
        failures = [failure for row in rows for failure in row.get("failures", [])]
        errors = [row for row in rows if "script_error" in row]
        summary = {"name": name, "kind": kind, "samples": times,
                   "attempts": sum(row.get("attempts", 0) for row in rows),
                   "failures": failures, "bytes": sum(row.get("bytes", 0) for row in rows)}
        if errors:
            summary["script_error"] = "; ".join(row["script_error"] for row in errors)
        if times:
            summary.update({"median": statistics.median(times), "p95": percentile(times, 95), "p99": percentile(times, 99), "max": max(times)})
        summaries.append(summary)
    return summaries


def prove():
    """Proves reconciliation catches missing, duplicate, wrong money, untracked and unanswered work."""
    page = '<table id="sale_totals"><tr><th>11% ضريبة</th><th>$1,234.56</th></tr></table><div data-change-helper-pounds-total="123456"></div>'
    if displayed_sale_money(page) != {"lbp_total": 123456, "vat_amounts": [Decimal("1234.56")]}:
        raise SystemExit("PROOF SELF-TEST FAILED: localized sale totals were not parsed")
    try:
        displayed_sale_money('<table id="sale_totals"></table>')
    except RuntimeError:
        pass
    else:
        raise SystemExit("PROOF SELF-TEST FAILED: missing displayed totals were accepted")
    end_date = datetime(2026, 12, 30).date()
    report_name, report_path = auxiliary_report_path("year-summary", end_date)
    if report_name != "summary_items" or "/2025-12-31/2026-12-30/" not in report_path:
        raise SystemExit("PROOF SELF-TEST FAILED: year summary range or endpoint is wrong")
    if auxiliary_report_path("detail-day", end_date)[1] != "/reports/detailed_sales/2026-12-30/2026-12-30/complete/all":
        raise SystemExit("PROOF SELF-TEST FAILED: daily report endpoint is wrong")
    if traffic_duration(30, 100.0, [{"attempts": 1, "ended_mono": 80.0}]) != 30:
        raise SystemExit("PROOF SELF-TEST FAILED: traffic duration ignored configured minimum")
    if traffic_duration(30, 100.0, [{"attempts": 1, "ended_mono": 131.0}]) != 31:
        raise SystemExit("PROOF SELF-TEST FAILED: traffic duration omitted in-flight completion")
    original_once = common.once
    try:
        common.once = lambda *args, **kwargs: (200, {}, "<html>no receipt</html>")
        failed_records = []
        try:
            request(None, "POST", "/sales/addPaymentAndComplete", {}, "finish", failed_records, require_receipt=True)
        except RuntimeError:
            pass
        else:
            raise SystemExit("PROOF SELF-TEST FAILED: finish without receipt was accepted")
        if failed_records[0]["samples"] or failed_records[0]["failures"][0]["reason"] != "missing positive receipt ID":
            raise SystemExit("PROOF SELF-TEST FAILED: missing receipt kept a successful sample")
    finally:
        common.once = original_once
    def fixture():
        """Builds plain rows representing three sales, two deliveries and stock."""
        expected = [{"sale_id": n, "register": 1, "lines": [{"item_id": 11+n, "quantity": 2, "price": 3.0, "discount": 0.0}], "due": "6.00"} for n in (1, 2, 3)]
        deliveries = [{"receiving_id": n, "lines": [{"item_id": 11+n, "quantity": 3}]} for n in (4, 5)]
        for sale in expected:
            sale.update({"lbp_total": 0, "vat_amounts": []})
        return {"expected": expected, "deliveries": deliveries, "unknown_sales": [], "unknown_deliveries": [], "new_receives": [], "sales": [(n, 101, "") for n in (1, 2, 3)], "sale_lines": {n: [(11+n, 2.0)] for n in (1, 2, 3)}, "sale_money_lines": {n: [(11+n, 2.0, 3.0, 0.0)] for n in (1, 2, 3)}, "taxes": {}, "payments": {n: 6.0 for n in (1, 2, 3)}, "saved_lbp": {str(n): "0" for n in (1, 2, 3)}, "saved_vat": {}, "sale_counts": Counter({1: 1, 2: 1, 3: 1}), "receive_counts": Counter({4: 1, 5: 1}), "receive_lines": {4: [(15, 3.0)], 5: [(16, 3.0)]}, "baseline_stock": {i: 100 for i in range(12, 17)}, "after_stock": {12: 98, 13: 98, 14: 98, 15: 103, 16: 103}, "inventory": {12: 98, 13: 98, 14: 98, 15: 103, 16: 103}, "employees": {1: 101}, "movements": [(f"POS {n}", 11+n, -2, 1) for n in (1,2,3)] + [(f"RECV {n}", 11+n, 3, 1) for n in (4,5)]}
    good = fixture()
    if compare_reconcile(good)["wrong"]:
        raise SystemExit("PROOF SELF-TEST FAILED: clean rows reported problems")
    cases = []
    bad_line = fixture(); bad_line["sale_lines"][1] = [(12, 9.0)]; cases.append(("spoiled line", bad_line))
    missing = fixture(); missing["sale_counts"][2] = 0; cases.append(("missing sale", missing))
    doubled = fixture(); doubled["expected"].append(dict(doubled["expected"][0])); cases.append(("doubled sale", doubled))
    bad_stock = fixture(); bad_stock["after_stock"][12] = 97; cases.append(("changed stock", bad_stock))
    bad_price = fixture(); bad_price["sale_money_lines"][1] = [(12, 2.0, 2.0, 0.0)]; cases.append(("wrong price", bad_price))
    bad_tax = fixture(); bad_tax["taxes"][1] = 1.0; cases.append(("wrong tax total", bad_tax))
    missing_vat = fixture(); missing_vat["saved_vat"]["1"] = [Decimal("1.00")]; cases.append(("missing VAT row", missing_vat))
    bad_lbp = fixture(); bad_lbp["saved_lbp"]["1"] = "1"; cases.append(("wrong LBP total", bad_lbp))
    untracked = fixture(); untracked["sales"].append((99, 101, "2026-01-01 12:00:00")); cases.append(("untracked sale", untracked))
    unanswered = fixture(); unanswered["unknown_deliveries"] = [{"receiver": 1, "time": "2026-01-01T12:00:00", "lines": [{"item_id": 99, "quantity": 1}]}]; cases.append(("delivery not saved", unanswered))
    for label, rows in cases:
        checked = compare_reconcile(rows)
        failed = (checked["wrong"] > 0 if label not in ("missing sale", "doubled sale", "untracked sale", "delivery not saved")
                  else checked["lost"] > 0 if label == "missing sale"
                  else checked["doubled"] > 0 if label == "doubled sale"
                  else bool(checked["untracked"]) if label == "untracked sale"
                  else checked["not_saved"] > 0)
        if not failed:
            raise SystemExit(f"PROOF SELF-TEST FAILED: did not report {label}")
    print("proof self-test: receipt/money parsing, report ranges, traffic timing, and reconciliation faults pass")


def baseline(database, items):
    """Reads the current per-item stock and highest sale id before one ramp step."""
    ids = ",".join(str(item["id"]) for item in items) or "0"
    stock = {int(row[0]): float(row[1] or 0) for row in database.sql(f"SELECT item_id,COALESCE(quantity,0) FROM ospos_item_quantities WHERE location_id=1 AND item_id IN ({ids})")}
    return {item["id"]: stock.get(item["id"], 0) for item in items}, int(database.one("SELECT COALESCE(MAX(sale_id),0) FROM ospos_sales") or 0), int(database.one("SELECT COALESCE(MAX(receiving_id),0) FROM ospos_receivings") or 0)


def profile_text(machine):
    """Formats the pod CPU and memory limits as a compact profile label."""
    return common.profile_text(machine)


def main():
    """Runs a register profile or sequential ramp and writes measurements and raw requests."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--registers", type=int, default=1)
    parser.add_argument("--seconds", type=float, default=60)
    parser.add_argument("--pause", choices=("real", "none"), default="real")
    parser.add_argument("--receivers", type=int, default=0)
    parser.add_argument("--with", dest="extra", choices=("backup", "year-summary", "detail-day"))
    parser.add_argument("--spread", action="store_true")
    parser.add_argument("--name", default="")
    parser.add_argument("--set", default="trial")
    parser.add_argument("--ramp", default="")
    parser.add_argument("--prove", action="store_true")
    args = parser.parse_args()
    if args.prove:
        prove()
        return
    counts = [int(value) for value in args.ramp.split(",")] if args.ramp else [args.registers]
    if any(value < 1 or value > 16 for value in counts) or args.seconds <= 0 or not 0 <= args.receivers <= 4:
        parser.error("registers/ramp must be 1..16, seconds positive, receivers 0..4")
    target = get_shop()
    items = load_items(target)
    size = data_size(target)
    machine_start = load_note()
    context = multiprocessing.get_context("spawn")
    all_workers, all_records, run_summaries = [], [], []
    script_errors = []
    resource_samples = []
    child_cpu_start = resource.getrusage(resource.RUSAGE_CHILDREN).ru_utime + resource.getrusage(resource.RUSAGE_CHILDREN).ru_stime
    limits = json.loads((Path(__file__).resolve().parent / "limits.json").read_text(encoding="utf8"))
    for count in counts:
        baseline_stock, baseline_sale_id, baseline_receive_id = baseline(target, items)
        queue, ready = context.Queue(), context.Queue()
        start_event = context.Event()
        processes = [context.Process(target=register_worker, args=(n, target.port, items, args.seconds, args.pause, args.spread, ready, start_event, queue)) for n in range(1, count + 1)]
        processes += [context.Process(target=receiving_worker, args=(n, target.port, items, args.seconds, args.pause, args.spread, ready, start_event, queue)) for n in range(1, args.receivers + 1)]
        if args.extra:
            processes.append(context.Process(target=auxiliary_worker, args=(args.extra, target.port, args.seconds / 60, start_event, ready, queue)))
        regular_processes = processes[:-1] if args.extra else processes
        for process in regular_processes:
            process.start()
        ready_count = 0
        startup_errors = []
        while ready_count < len(regular_processes):
            message = ready.get(timeout=180)
            ready_count += 1
            if not message.get("ready"):
                startup_errors.append(message.get("error", "worker failed to sign in"))
        if startup_errors:
            for process in processes:
                process.join(timeout=5)
            raise RuntimeError("worker sign-in failed: " + "; ".join(startup_errors))
        if args.extra:
            processes[-1].start()
            ready.get(timeout=180)
        run_start = time.perf_counter()
        monitor_stop = threading.Event()
        def monitor_resources():
            """Samples host and pod counters every two seconds during load."""
            while not monitor_stop.is_set():
                try:
                    resource_samples.append(load_note())
                except Exception as issue:
                    resource_samples.append({"at": now(), "error": str(issue)[:160]})
                monitor_stop.wait(2)
        monitor = threading.Thread(target=monitor_resources, daemon=True)
        monitor.start()
        start_event.set()
        workers = [queue.get(timeout=args.seconds + 240) for _ in processes]
        monitor_stop.set()
        monitor.join(timeout=5)
        for process in processes:
            process.join(timeout=30)
        records = [row for result in workers for row in result.get("records", [])]
        summaries = action_summaries(records)
        scan_times = [sample for row in records if row["kind"] in ("scan", "delivery scan") for sample in row.get("samples", [])]
        failures = sum(len(row.get("failures", [])) + int("script_error" in row) for row in records)
        attempts = sum(row.get("attempts", 0) for row in records)
        failure_rate = failures / max(1, attempts)
        step_workers = [worker for worker in workers if "register" in worker or "receiver" in worker]
        correctness = reconcile(target, step_workers, baseline_stock, baseline_sale_id, baseline_receive_id)
        step_errors = [row["script_error"] for row in records if "script_error" in row]
        script_errors.extend(step_errors)
        worker_errors = [result["error"] for result in workers if result.get("error")]
        traffic_seconds = traffic_duration(args.seconds, run_start, records)
        acknowledged_sales = sum(len(worker.get("expected", [])) for worker in step_workers)
        request_count = sum(row.get("attempts", 0) for row in records)
        action_limit_failed = any(
            action.get("script_error")
            or (action.get("attempts", 0) and len(action.get("failures", [])) / action["attempts"] > .05)
            or (action.get("p95") is not None and action["p95"] > limits.get(action["kind"], limits.get("page", [2, 5]))[1])
            for action in summaries
        )
        step_failed = (
            any(correctness.get(key) for key in ("lost", "doubled", "wrong", "ambiguous", "untracked", "not_saved"))
            or not correctness["details"]["receipt_checks"]
            or bool(worker_errors)
            or action_limit_failed
        )
        run_summaries.append({"registers": count, "seconds": args.seconds, "traffic_seconds": traffic_seconds, "elapsed_seconds": time.perf_counter() - run_start, "failure_rate": failure_rate, "script_error_count": len(step_errors), "scan_p95": percentile(scan_times, 95), "requests": request_count, "requests_per_second": request_count / traffic_seconds, "finished_sales": acknowledged_sales, "finished_sales_per_minute": 60 * acknowledged_sales / traffic_seconds, "step_failed": step_failed, "actions": summaries, "correctness": correctness, "worker_errors": worker_errors})
        all_workers.extend(step_workers)
        all_records.extend(records)
        discrepancy_counts = ", ".join(f"{key}={correctness.get(key, 0) if not isinstance(correctness.get(key), list) else len(correctness[key])}" for key in ("lost", "doubled", "wrong", "ambiguous", "untracked", "not_saved"))
        print(f"ramp {count}: {len(records)} requests, failures={failure_rate:.1%}, scan p95={percentile(scan_times, 95)}s, {discrepancy_counts}", flush=True)
        if args.ramp and step_failed:
            break
    script_errors = [row["script_error"] for row in all_records if "script_error" in row]
    machine_end = load_note()
    child_cpu_end = resource.getrusage(resource.RUSAGE_CHILDREN).ru_utime + resource.getrusage(resource.RUSAGE_CHILDREN).ru_stime
    machine_end["load_generator_children_cpu_seconds"] = round(child_cpu_end - child_cpu_start, 3)
    filename = common.safe_name(args.name or time.strftime("load-%Y%m%d-%H%M%S"))
    raw_path = RESULTS / f"{filename}.requests.jsonl"
    raw_path.write_text("".join(json.dumps(row, ensure_ascii=False) + "\n" for row in all_records), encoding="utf8")
    total_seconds = sum(sample for row in all_records for sample in row.get("samples", []))
    actions = action_summaries(all_records)
    pod = machine_start.get("pod", {})
    profile_name = profile_text(machine_start)
    traffic_seconds = sum(run["traffic_seconds"] for run in run_summaries)
    total_requests = sum(run["requests"] for run in run_summaries)
    total_sales = sum(run["finished_sales"] for run in run_summaries)
    value = {"kind": "load", "name": filename, "set": args.set, "profile": profile_name, "settings": common.settings(), "data_size": size, "machine_start": machine_start, "machine_end": machine_end, "actions": actions, "steps": [{"registers": r["registers"], "receivers": args.receivers, "pause": args.pause, "seconds": args.seconds, "traffic_seconds": r["traffic_seconds"], "requests": r["requests"], "requests_per_second": r["requests_per_second"], "finished_sales": r["finished_sales"], "finished_sales_per_minute": r["finished_sales_per_minute"], "step_failed": r["step_failed"], "actions": r["actions"], "correctness": r["correctness"]} for r in run_summaries], "summary": {"requests": total_requests, "traffic_seconds": traffic_seconds, "requests_per_second": total_requests / traffic_seconds, "finished_sales": total_sales, "finished_sales_per_minute": 60 * total_sales / traffic_seconds, "request_seconds_total": total_seconds, "runs": run_summaries, "resource_samples": resource_samples, "receivers": args.receivers, "pause": args.pause, "raw_requests": raw_path.name}}
    write_json(RESULTS / f"{filename}.json", value)
    correctness = run_summaries[-1]["correctness"]
    if args.registers and not any(step["correctness"]["details"]["receipt_checks"] for step in run_summaries): raise SystemExit("SCRIPT ERROR: NO SALE WAS FINISHED, SO THIS RUN PROVES NOTHING")
    print(f"correctness: lost={correctness['lost']} doubled={correctness['doubled']} wrong={correctness['wrong']}; results/{filename}.json", flush=True)
    if script_errors:
        raise SystemExit(1)


if __name__ == "__main__":
    main()
