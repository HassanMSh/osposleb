"""Times direct HTTP actions against the isolated performance shop."""
import argparse
import csv
import http.client
import hashlib
import io
import json
import os
import re
import statistics
import subprocess
import sys
import time
from datetime import date, timedelta
from pathlib import Path
from urllib.parse import urlencode
from urllib.parse import urlsplit

from common import RESULTS, data_size, load_note, now, refused, shop, write_json


def clean_body(text):
    """Turns an HTML error page into a short readable message."""
    return re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", text)).strip()[:3000]


def last_app_log(session):
    """Reads the last line of the newest application log after an HTTP 500."""
    command='file=$(find /app/writable/logs -type f -printf "%T@ %p\\n" 2>/dev/null | sort -nr | head -n 1 | cut -d" " -f2-); [ -n "$file" ] && tail -n 1 "$file" || true'
    result=subprocess.run(["docker","exec",session.shop.app,"sh","-c",command],check=False,capture_output=True,text=True)
    return result.stdout.strip()[-1200:]


def script_failure(name, kind, error):
    """Represents a script fault without inventing an HTTP sample."""
    return {"name":name,"kind":kind,"samples":[],"attempts":0,"failures":[],"bytes":0,"script_error":str(error)}


def action(name, kind, path, method="GET", data=None, user="owner"):
    """Builds one named HTTP request for the action plan."""
    return {"name": name, "kind": kind, "path": path, "method": method, "data": data, "user": user}


def report_actions(end, spans, customer_id, employee_id):
    """Builds the report URLs from controller route signatures."""
    output = [action("overview_totals", "report", "/reports/overview/totals")]
    for period in ("day", "week", "month"):
        output.append(action("overview_graph_" + period, "report", "/reports/overview/graph?" + urlencode({"period": period})))
    types = ("sales", "categories", "customers", "suppliers", "items", "employees", "taxes", "sales_taxes", "discounts")
    for days in spans:
        first = (date.fromisoformat(end) - timedelta(days=days - 1)).isoformat()
        for name in types:
            suffix = "/0" if name == "discounts" else ""
            output += [action(f"summary_{name}_{days}", "report", f"/reports/summary_{name}/{first}/{end}/complete/all{suffix}"),
                       action(f"graphical_{name}_{days}", "report", f"/reports/graphical_summary_{name}/{first}/{end}/complete/all{suffix}")]
        output += [action(f"summary_payments_{days}", "report", f"/reports/summary_payments/{first}/{end}"),
                   action(f"summary_expenses_categories_{days}", "report", f"/reports/summary_expenses_categories/{first}/{end}/complete"),
                   action(f"graphical_payments_{days}", "report", f"/reports/graphical_summary_payments/{first}/{end}/complete/all"),
                   action(f"graphical_expenses_categories_{days}", "report", f"/reports/graphical_summary_expenses_categories/{first}/{end}/complete"),
                   action(f"detailed_sales_{days}", "report", f"/reports/detailed_sales/{first}/{end}/complete/all"),
                   action(f"detailed_receivings_{days}", "report", f"/reports/detailed_receivings/{first}/{end}/all/all"),
                   action(f"specific_customers_{days}", "report", f"/reports/specific_customers/{first}/{end}/{customer_id}/complete/all"),
                   action(f"specific_employees_{days}", "report", f"/reports/specific_employees/{first}/{end}/{employee_id}/complete"),
                   action(f"specific_suppliers_{days}", "report", f"/reports/specific_suppliers/{first}/{end}/31/complete"),
                   action(f"specific_discounts_{days}", "report", f"/reports/specific_discounts/{first}/{end}/0/complete/0")]
    output += [action("inventory_low", "report", "/reports/inventory_low"), action("inventory_summary", "report", "/reports/inventory_summary/all/all")]
    return output


def daily_actions(today, items, item_count, sale_id, customer_id, employee_id, barcode_part):
    """Builds daily shop requests with encoded Arabic and full-word searches."""
    from seed import GENERIC
    word = GENERIC[0].split()[0]
    absent = "perf-no-such-word-991"
    result = [action("home", "page", "/home"), action("sale_open", "page", "/sales"),
              action("sale_scan", "scan", "/sales/add", "POST", {"item": items[0][1]}, "reg1"),
              action("sale_search_arabic", "search", "/sales/itemSearch?" + urlencode({"term": "خب"}), user="reg1"),
              action("sale_search_word", "search", "/sales/itemSearch?" + urlencode({"term": word}), user="reg1"),
              action("sale_search_missing", "search", "/sales/itemSearch?" + urlencode({"term": absent}), user="reg1"),
              action("sale_search_barcode_part", "search", "/sales/itemSearch?" + urlencode({"term": barcode_part}), user="reg1"),
              action("sale_cancel_scan_cart", "page", "/sales/cancel", "POST", {}, "reg1"),
              action("receiving_open", "page", "/receivings", user="keeper1"),
              action("receiving_scan", "scan", "/receivings/add", "POST", {"item": items[0][1]}, "keeper1"),
              action("receiving_search_arabic", "search", "/receivings/itemSearch?" + urlencode({"term": "خب"}), user="keeper1"),
              action("receiving_search_word", "search", "/receivings/itemSearch?" + urlencode({"term": word}), user="keeper1"),
              action("receiving_search_missing", "search", "/receivings/itemSearch?" + urlencode({"term": absent}), user="keeper1"),
              action("receiving_search_barcode_part", "search", "/receivings/itemSearch?" + urlencode({"term": barcode_part}), user="keeper1"),
              action("receiving_cancel_scan_cart", "page", "/receivings/cancelReceiving", "POST", {}, "keeper1"),
              action("items_open", "page", "/items"), action("item_form_open", "page", f"/items/view/{items[0][2]}"),
              {**action("item_form_save", "page", f"/items/view/{items[0][2]}", "GET"), "save_same_form": True},
              action("suppliers", "page", "/suppliers"), action("supplier_form", "page", "/suppliers/view/-1"),
              
              action("daily_sales", "page", "/sales/manage", user="reg1"),
              action("sale_return_open", "return", f"/sales/add", "POST", {"item": f"POS {sale_id}"}, "reg1"),
              action("sale_receipt_old", "return", f"/sales/receipt/{sale_id}", user="reg1")]
    for label, offset in (("first", 0), ("page_100", 2475), ("last", max(0, item_count - 25))):
        result.append(action(f"items_{label}", "page", "/items/search?" + urlencode({"search": "", "sort": "item_id", "order": "asc", "offset": offset, "limit": 25, "start_date": "2010-01-01", "end_date": today, "stock_location": 1})))
    result += [action("items_search_name", "search", "/items/search?" + urlencode({"search": word, "sort": "item_id", "order": "asc", "offset": 0, "limit": 25, "start_date": "2010-01-01", "end_date": today, "stock_location": 1})),
               action("items_search_missing", "search", "/items/search?" + urlencode({"search": absent, "sort": "item_id", "order": "asc", "offset": 0, "limit": 25, "start_date": "2010-01-01", "end_date": today, "stock_location": 1})),
               action("items_search_barcode", "search", "/items/search?" + urlencode({"search": items[0][1], "sort": "item_id", "order": "asc", "offset": 0, "limit": 25, "start_date": "2010-01-01", "end_date": today, "stock_location": 1})),
               action("items_sort_name", "page", "/items/search?" + urlencode({"search": "", "sort": "name", "order": "asc", "offset": 0, "limit": 25, "start_date": "2010-01-01", "end_date": today, "stock_location": 1}))]
    for label, first in (("today", today), ("30d", (date.fromisoformat(today) - timedelta(days=29)).isoformat()), ("year", (date.fromisoformat(today) - timedelta(days=364)).isoformat())):
        query = urlencode({"start_date": first, "end_date": today, "limit": 25, "offset": 0, "sort": "sale_time", "order": "desc"})
        result += [action(f"daily_sales_table_{label}", "page", "/sales/search?" + query, user="reg1"),
                   action(f"daily_sales_figures_{label}", "page", "/sales/periodFigures?" + urlencode({"period": "range", "start_date": first, "end_date": today}), user="reg1")]
    return result


def fields(page):
    """Reads enabled item form fields and selected values from its HTML."""
    import html
    match = re.search(r'<form[^>]*id="item_form".*?</form>', page, re.S)
    if not match:
        raise ValueError("item form was not present")
    output = []
    for tag in re.findall(r"<input[^>]*>|<select.*?</select>|<textarea.*?</textarea>", match[0], re.S):
        if not re.search(r'name="[^"]+"', tag) or re.search(r'type="(file|submit|button)"', tag) or " disabled" in tag.split(">", 1)[0]:
            continue
        key = re.search(r'name="([^"]+)"', tag)[1]
        if tag.startswith("<select"):
            option = re.search(r'<option value="([^"]*)"[^>]*selected', tag) or re.search(r'<option value="([^"]*)"', tag)
            value = option[1] if option else ""
        elif tag.startswith("<textarea"):
            value = re.sub(r"<[^>]+>", "", tag)
        elif re.search(r'type="(checkbox|radio)"', tag):
            if "checked" not in tag:
                continue
            value = re.search(r'value="([^"]*)"', tag)[1]
        else:
            found = re.search(r'value="([^"]*)"', tag)
            value = found[1] if found else ""
        output.append((key, html.unescape(value)))
    return output


def prepare_save(session, item):
    """Reads the item form before timing and returns its submitted action."""
    page = session.get(item["path"])
    payload = fields(page)
    form = re.search(r'<form[^>]*id="item_form"[^>]*>', page)
    endpoint = re.search(r'action="([^"]+)', form[0]) if form else None
    if not endpoint:
        raise ValueError("item form action was not present")
    path = urlsplit(endpoint[1]).path
    return {**item, "path": path, "method": "POST", "data": payload,
            "save_same_form": False, "verify_save": True}


def dispatch(session, item):
    """Sends an action through the probe-aware or ordinary HTTP path."""
    if item.get("perf_id"):
        return request_with_perf_id(session, item["method"], item["path"], item["data"], item["perf_id"])
    return session.raw(item["method"], item["path"], item["data"], ajax=True, timeout=180)


def sale_repeat_barcode(barcodes, count, layout):
    """Selects the last added sale item for a same-item quantity repeat."""
    return barcodes[count + 2] if layout == "restaurant" else barcodes[count]


def receiving_edit_data(page, item_id):
    """Builds a receiving quantity edit using the rendered cart's required fields."""
    currency = re.search(r'data-currency="(USD|LBP)"', page)
    quantity = re.search(
        r'<input(?=[^>]*name="receiving_quantity")(?=[^>]*form="cart_1")[^>]*value="([^"]*)"', page)
    if not currency or not quantity:
        raise ValueError("receiving cart did not show currency and receiving quantity")
    return {"item_id": item_id, "price": "0.50", "quantity": "2", "free_quantity": "0",
            "discount": "0", "discount_type": "0", "location": "1", "description": "",
            "serialnumber": "", "currency": currency[1], "receiving_quantity": quantity[1]}


def measure(session, item, repeat):
    """Times one HTTP request and distinguishes app answers from script errors."""
    if item.get("save_same_form"):
        item = prepare_save(session, item)
    samples, failures, status, size, error, last = [], [], None, 0, "", ""
    count = min(3, repeat) if item["kind"] == "report" else repeat
    index = 0
    while index < count:
        try:
            start = time.perf_counter()
            status, _, last = dispatch(session, item)
            elapsed = time.perf_counter() - start
            size = len(last.encode("utf8"))
            refusal = (refused(status, last)
                       or (item.get("verify_save") and '"success":true' not in last.replace(" ", "")))
            if refusal:
                reason = clean_body(last) or f"HTTP {status}"
                if status >= 500:
                    reason += " | app log: " + last_app_log(session)
                failures.append({"status": status, "reason": reason[:3000], "seconds": elapsed})
                error = reason[:3000]
                if item["kind"] == "report":
                    break
            else:
                samples.append(elapsed)
            if item["kind"] == "report" and index == 0:
                if elapsed > 20:
                    count = min(count, 2)
        except Exception as exc:
            elapsed = 180.0 if isinstance(exc, TimeoutError) or "timed out" in str(exc).lower() else 0.0
            failures.append({"status": "timeout" if elapsed else None, "reason": str(exc)[:1200], "seconds": elapsed})
            if isinstance(exc, TimeoutError) or "timed out" in str(exc).lower():
                status, error = "timeout", str(exc)[:1200]
                if session.conn:
                    session.conn.close()
                    session.conn = None
                try: session.login()
                except Exception as login_error: return {**script_failure(item["name"], item["kind"], login_error), "attempts": index + 1, "failures": failures}
                break
            if session.conn:
                session.conn.close()
                session.conn=None
            try: session.login()
            except Exception as login_error: exc=login_error
            return {**script_failure(item["name"], item["kind"], exc), "attempts": index + 1, "failures": failures}
        index += 1
    return {"name": item["name"], "kind": item["kind"], "samples": samples, "attempts": len(samples) + len(failures), "failures": failures,
            "cold_seconds": samples[0] if samples else None, "median_seconds": statistics.median(samples) if samples else None,
            "max_seconds": max(samples) if samples else None, "status": status, "bytes": size, "error": error}


def request_with_perf_id(session, method, path, data, request_id):
    """Sends one fresh HTTP request with a probe correlation header."""
    body = urlencode(data or {}).encode() if data is not None else None
    headers = {"Host":f"127.0.0.1:{session.shop.port}","Accept":"text/html,application/json",
               "Cookie":"; ".join(f"{k}={v}" for k,v in session.cookies.items()),
               "X-Requested-With":"XMLHttpRequest","X-OSPOS-Idle":"0","X-Perf-Id":request_id}
    if body is not None: headers["Content-Type"]="application/x-www-form-urlencoded"
    conn=http.client.HTTPConnection("127.0.0.1",session.shop.port,timeout=180)
    try:
        conn.request(method,path,body,headers); response=conn.getresponse(); text=response.read().decode("utf8","replace")
        for cookie in response.headers.get_all("Set-Cookie") or []:
            key,value=cookie.split(";",1)[0].split("=",1); session.cookies[key]=value
        return response.status,response.getheader("Location") or "",text
    finally:
        conn.close()


def due(page):
    """Extracts the amount tendered from the register HTML."""
    match = re.search(r'<input[^>]*name="amount_tendered"[^>]*>', page)
    value = re.search(r'value="([^"]*)"', match[0]) if match else None
    if not value:
        raise ValueError("register did not show amount_tendered")
    return value[1].replace(",", "")


def sign_in(session):
    """Measures one fresh account sign-in as a single action."""
    start = time.perf_counter()
    try:
        session.login()
        elapsed = time.perf_counter() - start
        return {"name":"sign_in", "kind":"page", "samples":[elapsed], "attempts":1, "failures":[], "bytes":0}
    except Exception as exc:
        return {"name":"sign_in", "kind":"page", "samples":[], "attempts":1,
                "failures":[{"status":None,"reason":str(exc)[:1200],"seconds":time.perf_counter()-start}],
                "bytes":0, "script_error":str(exc)}


def period_counts(db, first, last):
    """Counts saved sales, lines and tax rows inside fixed inclusive dates."""
    return {"start":first,"end":last,
            "sales":int(db.one(f"SELECT COUNT(*) FROM ospos_sales WHERE sale_status=0 AND sale_time >= '{first} 00:00:00' AND sale_time < DATE_ADD('{last}', INTERVAL 1 DAY)") or 0),
            "lines":int(db.one(f"SELECT COUNT(*) FROM ospos_sales_items i JOIN ospos_sales s ON s.sale_id=i.sale_id WHERE s.sale_status=0 AND s.sale_time >= '{first} 00:00:00' AND s.sale_time < DATE_ADD('{last}', INTERVAL 1 DAY)") or 0),
            "tax_rows":int(db.one(f"SELECT COUNT(*) FROM ospos_sales_taxes t JOIN ospos_sales s ON s.sale_id=t.sale_id WHERE s.sale_status=0 AND s.sale_time >= '{first} 00:00:00' AND s.sale_time < DATE_ADD('{last}', INTERVAL 1 DAY)") or 0)}


def session_bytes(db, session):
    """Reads the current browser session row size by its cookie value."""
    session_id=session.cookies.get("ospos_session", "")
    if not re.fullmatch(r"[A-Za-z0-9]{32,40}",session_id):
        return 0
    return int(db.one("SELECT COALESCE(MAX(LENGTH(data)),0) FROM ospos_sessions WHERE id='"+session_id+"' AND ip_address='127.0.0.1'") or 0)


def parse_slow_log(raw):
    """Reads statement timing, row counts and SQL text from a MariaDB slow log."""
    queries=[]
    for entry in re.split(r"# Time:",raw)[1:]:
        timing=re.search(r"# Query_time: ([0-9.]+).*?Rows_examined: (\d+)",entry,re.S)
        statement=re.search(r"SET timestamp=\d+;\s*(.*?);\s*$",entry,re.S)
        if timing and statement:
            queries.append({"seconds":float(timing[1]),"rows_examined":int(timing[2]),"sql":statement[1].strip()})
    return queries


def measure_return(session, sale_id):
    """Times loading a prior sale into return mode, then cancels it safely."""
    session.post("/sales/changeMode", {"mode":"return"}, ajax=True)
    start=time.perf_counter()
    try:
        status,_,body=session.raw("POST","/sales/add",{"item":f"POS {sale_id}"},ajax=True,timeout=180)
        elapsed = time.perf_counter()-start
        failed = refused(status, body)
        return {"name":"sale_return_open","kind":"return","samples":[] if failed else [elapsed],"attempts":1,"failures":[{"status":status,"reason":clean_body(body),"seconds":elapsed}] if failed else [],"status":status,"bytes":len(body.encode())}
    except Exception as exc:
        if isinstance(exc,TimeoutError) or "timed out" in str(exc).lower():
            if session.conn:
                session.conn.close()
                session.conn=None
            return {"name":"sale_return_open","kind":"return","samples":[],"attempts":1,"failures":[{"status":"timeout","reason":str(exc)[:1200],"seconds":180.0}],"status":"timeout","bytes":0,"error":str(exc)[:1200]}
        return script_failure("sale_return_open","return",exc)
    finally:
        try:
            session.post("/sales/cancel",{},ajax=True)
            session.post("/sales/changeMode",{"mode":"sale"},ajax=True)
        except Exception:
            if session.conn:
                session.conn.close()
                session.conn=None
            session.login()


def line_actions(session, db, barcodes, sizes, profile, prefixes=(), sink=None):
    """Builds, measures and cancels carts for both till layouts."""
    rows = sink if sink is not None else []
    if len(set(barcodes)) < 410:
        raise ValueError(f"line test needs 410 distinct active barcodes; found {len(set(barcodes))}")
    original = db.one("SELECT value FROM ospos_app_config WHERE `key`='till_layout'") or "shop"
    wants=lambda name:not prefixes or any(p in name for p in prefixes)
    try:
        for layout in ("shop", "restaurant"):
            if not any(wants(f"sale_{layout}_{count}_scan") for count in sizes):
                continue
            db.sql("UPDATE ospos_app_config SET value='" + layout + "' WHERE `key`='till_layout';")
            subprocess.run(["docker", "exec", session.shop.app, "sh", "-c", "find /app/writable/cache -mindepth 1 -not -name index.html -delete"], check=True, capture_output=True)
            db.sql("DELETE FROM ospos_sessions;")
            session.login()
            for count in sizes:
                if not wants(f"sale_{layout}_{count}_scan"):
                    continue
                session.post("/sales/cancel", {}, ajax=True)
                page = ""
                for n in range(count):
                    status, _, page = session.raw("POST", "/sales/add", {"item": barcodes[n]}, ajax=True, timeout=180)
                    if refused(status, page):
                        raise RuntimeError(f"sale scan got HTTP {status}")
                samples=[]; status=200; body=page
                for n in range(3):
                    start = time.perf_counter(); status, _, body = session.raw("POST", "/sales/add", {"item": barcodes[count+n]}, ajax=True, timeout=180); elapsed = time.perf_counter()-start
                    if refused(status, body):
                        raise RuntimeError(f"sale measured scan refused: HTTP {status} {clean_body(body)[:300]}")
                    samples.append(elapsed)
                row_bytes = session_bytes(db,session)
                scan_bad=refused(status, body)
                rows.append({"name": f"sale_{layout}_{count}_scan", "kind": "scan", "samples": samples if not scan_bad else samples[:-1], "attempts":3,"failures":[{"status":status,"reason":clean_body(body),"seconds":0}] if scan_bad else [],"status": status, "bytes": len(body.encode()), "session_bytes": int(row_bytes or 0)})
                repeat_code = sale_repeat_barcode(barcodes, count, layout)
                start = time.perf_counter(); status, _, page = session.raw("POST", "/sales/add", {"item": repeat_code}, ajax=True, timeout=180)
                elapsed=time.perf_counter()-start; bad=refused(status, page)
                rows.append({"name": f"sale_{layout}_{count}_repeat", "kind": "scan", "samples": [] if bad else [elapsed],"attempts":1,"failures":[{"status":status,"reason":clean_body(page),"seconds":elapsed}] if bad else [], "status": status, "bytes": len(page.encode()), "session_bytes": int(row_bytes or 0)})
                price_input=re.search(r'<input[^>]*name="price"[^>]*form="cart_1"[^>]*>',page)
                price=re.search(r'value="([^"]*)"',price_input[0]) if price_input else None
                if not price: raise ValueError("cart did not show price")
                start = time.perf_counter(); status, _, page = session.raw("POST", "/sales/editItem/1", {"quantity":"2","discount":"0","discount_type":"0","price":price[1],"location":"1","description":"","serialnumber":""}, ajax=True, timeout=180)
                elapsed=time.perf_counter()-start; bad=refused(status, page)
                rows.append({"name": f"sale_{layout}_{count}_quantity", "kind": "page", "samples": [] if bad else [elapsed],"attempts":1,"failures":[{"status":status,"reason":clean_body(page),"seconds":elapsed}] if bad else [], "status": status, "bytes": len(page.encode()), "session_bytes": int(row_bytes or 0)})
                start = time.perf_counter(); status, _, page = session.raw("POST", "/sales/addPaymentAndComplete", {"amount_tendered": due(page)}, ajax=True, timeout=180); elapsed = time.perf_counter()-start
                doc = re.search(r'id="sale_id">[^<]*?(\d+)\s*</div>', page)
                expected = count + 3
                actual = db.one(f"SELECT COUNT(DISTINCT item_id) FROM ospos_sales_items WHERE sale_id={doc[1]}") if doc else "0"
                if status < 400 and int(actual) != expected: raise ValueError(f"finished sale has {actual} lines; expected {expected}")
                bad = not doc or refused(status, page)
                rows.append({"name": f"sale_{layout}_{count}_finish", "kind": "finish", "samples": [] if bad else [elapsed], "attempts":1,"failures":[{"status":status,"reason":clean_body(page) or "finish receipt missing","seconds":elapsed}] if bad else [], "status": status, "bytes": len(page.encode()), "session_bytes": int(row_bytes or 0), "document_lines": int(actual)})
                session.post("/sales/cancel", {}, ajax=True)
        if not any(wants(f"delivery_{count}_scan") for count in sizes): return rows
        session = type(session)(session.shop, "keeper1").login()
        for count in sizes:
            if not wants(f"delivery_{count}_scan"):
                continue
            session.post("/receivings/cancelReceiving", {}, ajax=True)
            session.post("/receivings/changeMode", {"mode":"receive"}, ajax=True)
            session.post("/receivings/setSupplier", {"supplier_id":"31"}, ajax=True)
            page = ""
            for n in range(count):
                status, _, page = session.raw("POST", "/receivings/add", {"item":barcodes[n]}, ajax=True, timeout=180)
                if refused(status, page): raise RuntimeError(f"delivery setup scan refused: HTTP {status}")
            samples=[]; lines=count+3
            for n in range(3):
                start = time.perf_counter(); status, _, page = session.raw("POST", "/receivings/add", {"item":barcodes[count+n]}, ajax=True, timeout=180); elapsed=time.perf_counter()-start
                if refused(status, page): raise RuntimeError(f"delivery measured scan refused: HTTP {status}")
                samples.append(elapsed)
            scan_bad=refused(status, page)
            rows.append({"name": f"delivery_{count}_scan", "kind":"scan", "samples":samples if not scan_bad else samples[:-1],"attempts":3,"failures":[{"status":status,"reason":clean_body(page),"seconds":0}] if scan_bad else [], "status":status, "bytes":len(page.encode()),"session_bytes":session_bytes(db,session)})
            start = time.perf_counter(); status, _, page = session.raw("POST", "/receivings/add", {"item":barcodes[0]}, ajax=True, timeout=180)
            elapsed=time.perf_counter()-start; bad=refused(status, page)
            rows.append({"name": f"delivery_{count}_repeat", "kind":"scan", "samples":[] if bad else [elapsed],"attempts":1,"failures":[{"status":status,"reason":clean_body(page),"seconds":elapsed}] if bad else [], "status":status, "bytes":len(page.encode()),"session_bytes":session_bytes(db,session)})
            item_id=db.one("SELECT item_id FROM ospos_items WHERE item_number='"+barcodes[0]+"' LIMIT 1")
            edit_data = receiving_edit_data(page, item_id)
            start=time.perf_counter(); status,_,page=session.raw("POST","/receivings/editItem/1",edit_data,ajax=True,timeout=180); elapsed=time.perf_counter()-start
            bad=refused(status, page)
            rows.append({"name":f"delivery_{count}_quantity","kind":"page","samples":[] if bad else [elapsed],"attempts":1,"failures":[{"status":status,"reason":clean_body(page),"seconds":elapsed}] if bad else [],"status":status,"bytes":len(page.encode()),"session_bytes":session_bytes(db,session)})
            if bad:
                session.post("/receivings/cancelReceiving", {}, ajax=True)
                continue
            start = time.perf_counter(); status, _, page = session.raw("POST", "/receivings/complete", {"payment_type":"Cash","amount_tendered":""}, ajax=True, timeout=900); elapsed=time.perf_counter()-start
            doc = re.search(r'id="sale_id">[^<]*?RECV (\d+)', page)
            actual = db.one(f"SELECT COUNT(*) FROM ospos_receivings_items WHERE receiving_id={doc[1]}") if doc else "0"
            if status < 400 and int(actual) != lines: raise ValueError(f"delivery has {actual} lines; expected {lines}")
            bad=not doc or int(actual)!=lines or refused(status, page)
            rows.append({"name": f"delivery_{count}_finish", "kind":"finish", "samples":[] if bad else [elapsed], "attempts":1,"failures":[{"status":status,"reason":clean_body(page) or "delivery receipt missing or line count mismatch","seconds":elapsed}] if bad else [], "status":status,"bytes":len(page.encode()),"session_bytes":session_bytes(db,session),"document_lines":int(actual)})
    finally:
        db.sql("UPDATE ospos_app_config SET value='" + original + "' WHERE `key`='till_layout'; DELETE FROM ospos_sessions;")
        subprocess.run(["docker", "exec", session.shop.app, "sh", "-c", "find /app/writable/cache -mindepth 1 -not -name index.html -delete"], check=True, capture_output=True)
    return rows


def profile_request(db, session, item, repeat):
    """Runs an action with MariaDB slow logging and summarizes its captured queries."""
    if item.get("save_same_form"):
        item = prepare_save(session, item)
    old = db.sql("SELECT @@GLOBAL.slow_query_log,@@GLOBAL.long_query_time,@@GLOBAL.log_output,@@GLOBAL.slow_query_log_file")[0]
    log = "/var/lib/mysql/perf-slow.log"
    result = None
    try:
        db.sql(f"SET GLOBAL slow_query_log=1,long_query_time=0,log_output='FILE',slow_query_log_file='{log}';")
        db.sql(f"SET GLOBAL slow_query_log_file='{log}';")
        subprocess.run(["docker", "exec", db.db, "sh", "-c", f": > {log}"], check=True, capture_output=True)
        request_id=f"perf-{os.getpid()}-{time.time_ns()}"
        measured=dict(item,perf_id=request_id)
        result = measure(session, measured, 1)
        raw = subprocess.run(["docker", "exec", db.db, "cat", log], check=True, capture_output=True, text=True).stdout
        queries = parse_slow_log(raw)
        shapes = {}
        for query in queries:
            shape = re.sub(r"'[^']*'|\b\d+(?:\.\d+)?\b", "?", query["sql"])
            if shape not in shapes: shapes[shape] = {"count":0,"seconds":0}
            shapes[shape]["count"] += 1; shapes[shape]["seconds"] += query["seconds"]
        top = sorted(queries, key=lambda q:q["seconds"], reverse=True)[:5]
        for query in top:
            sql = query["sql"]
            select = sql[sql.upper().find("SELECT"):] if "SELECT" in sql.upper() else ""
            try:
                query["explain"] = db.sql("EXPLAIN " + select) if select and not re.search(r"TEMPORARY|CREATE", sql, re.I) else "not explained: temporary/non-select statement"
            except Exception as exc:
                query["explain"] = "not explained: " + str(exc)[:500]
            query["sql"] = sql[:600]
        probe=subprocess.run(["docker","exec",session.shop.app,"cat","/tmp/perf-probe.jsonl"],check=False,capture_output=True,text=True).stdout.splitlines()
        php=next((row for line in reversed(probe) if (row:=json.loads(line)).get("request_id")==request_id),{})
        result["diagnosis"] = {"request_id":request_id,"queries":len(queries),"query_seconds":sum(q["seconds"] for q in queries),"rows_examined":sum(q["rows_examined"] for q in queries),"top":top,"shapes":{k:v for k,v in shapes.items() if v["count"] > 5},"php_seconds":php.get("seconds"),"php_peak_bytes":php.get("peak_bytes"),"probe_missing":not bool(php)}
    finally:
        db.sql(f"SET GLOBAL slow_query_log={old[0]},long_query_time={old[1]},log_output='{old[2]}',slow_query_log_file='{old[3]}';")
    return result


def profile_return(db, session, sale_id):
    """Profiles a receipt return lookup and restores the cashier to sale mode."""
    session.post("/sales/changeMode",{"mode":"return"},ajax=True)
    try:
        return profile_request(db,session,action("sale_return_open","return","/sales/add","POST",{"item":f"POS {sale_id}"},"reg1"),1)
    finally:
        session.post("/sales/cancel",{},ajax=True)
        session.post("/sales/changeMode",{"mode":"sale"},ajax=True)


def bulk_actions(db, session, items, profile, prefixes=(), sink=None):
    """Imports two fresh CSV batches, cleans their database rows, then times backup steps."""
    output=sink if sink is not None else []
    wants=lambda name:not prefixes or any(p in name for p in prefixes)
    header=["Id","Barcode","Item Name","Category","Supplier ID","Cost Price","Unit Price","Tax 1 Name","Tax 1 Percent","Tax 2 Name","Tax 2 Percent","Reorder Level","Description","Allow Alt Description","Item has Serial Number","Image","HSN","Stock Type","Tax Mode","Tax Exemption Reason","location_stock"]
    for count in (1000,5000):
        if not wants(f"bulk_import_{count}"):
            continue
        start_id=int(db.one("SELECT COALESCE(MAX(item_id),0)+1 FROM ospos_items")); data=io.StringIO(); writer=csv.writer(data); writer.writerow(header)
        expected_barcodes=set()
        for n in range(count):
            stem=f"209933{start_id+n:06d}"; check=(10-sum(int(c)*(3 if i%2 else 1) for i,c in enumerate(stem))%10)%10
            expected_barcodes.add(stem+str(check))
            writer.writerow(["",stem+str(check),f"Perf bulk {start_id+n}","متفرقات","31","0.50","0.75","","","","","10","","","","","","stock","no vat","exempt","100"])
        start=time.perf_counter()
        try:
            status,_,body=session.raw("POST","/items/importCsvFile/",{},files={"file_path":("perf.csv",data.getvalue().encode("utf8"))},ajax=True,timeout=900)
            elapsed=time.perf_counter()-start
            output.append({"name":f"bulk_import_{count}","kind":"bulk","samples":[elapsed],"attempts":1,"failures":[],"status":status,"bytes":len(body.encode())})
            actual_barcodes={r[0] for r in db.sql("SELECT item_number FROM ospos_items WHERE item_number IN (" + barcode_sql(expected_barcodes) + ")")}
            if status >= 400 or actual_barcodes != expected_barcodes or re.search(r'"success"\s*:\s*false',body,re.I):
                output[-1]["samples"]=[]
                output[-1]["failures"]=[{"status":status,"reason":clean_body(body) or f"expected {count} exact barcodes, found {len(actual_barcodes)}","seconds":elapsed}]
        except Exception as exc:
            elapsed=time.perf_counter()-start
            output.append({"name":f"bulk_import_{count}","kind":"bulk","samples":[],"attempts":1,
                           "failures":[{"status":"timeout" if "timed out" in str(exc).lower() else None,
                                        "reason":str(exc)[:1200],"seconds":elapsed}],"bytes":0})
        finally:
            cleanup_bulk_import(db, expected_barcodes)
    backup_start=time.perf_counter(); backup_ok=True; backup_bytes=0
    subprocess.run(["docker","exec",db.db,"sh","-c","rm -rf /tmp/perf-shop-backup && mkdir -p /tmp/perf-shop-backup/uploads"],check=True,capture_output=True)
    steps=[("backup_dump",lambda:subprocess.run(["docker","exec",db.db,"sh","-c","mysqldump --single-transaction --routines --triggers --default-character-set=utf8mb4 -uroot -ppointofsale ospos > /tmp/perf-shop-backup/database.sql"],capture_output=True,text=True,timeout=900)),
           ("backup_uploads",lambda:copy_uploads(session.shop.app,db.db)),
           ("backup_manifest",lambda:subprocess.run(["docker","exec",db.db,"sh","-c","set -e; command -v sha256sum >/dev/null; command -v cut >/dev/null; sha=$(sha256sum /tmp/perf-shop-backup/database.sql | cut -d' ' -f1); printf 'Backup format: 1\\nContents: database.sql, uploads/\\nDatabase SHA-256: %s\\n' \"$sha\" > /tmp/perf-shop-backup/manifest.txt"],capture_output=True,text=True,timeout=900)),
           ("backup_archive",lambda:subprocess.run(["docker","exec",db.db,"sh","-c","tar -czf /tmp/perf-shop-backup.tar.gz -C /tmp/perf-shop-backup database.sql manifest.txt uploads"],capture_output=True,text=True,timeout=900)),
           ("backup_member_check",lambda:subprocess.run(["docker","exec",db.db,"sh","-c","tar -tzf /tmp/perf-shop-backup.tar.gz"],capture_output=True,text=True,timeout=900))]
    backup_selected=not prefixes or any(p.startswith("backup_") for p in prefixes)
    if backup_selected:
        for label,run_step in steps:
            step_start=time.perf_counter()
            try:
                result=run_step(); elapsed=time.perf_counter()-step_start
                if result.returncode: raise RuntimeError((result.stderr or result.stdout or f"exit {result.returncode}")[-1200:])
                if label=="backup_member_check":
                    members=set(result.stdout.splitlines())
                    if not {"database.sql","manifest.txt"} <= members or not any(name.startswith("uploads/") for name in members): raise RuntimeError("archive is missing required members")
                    backup_bytes=int(subprocess.check_output(["docker","exec",db.db,"stat","-c","%s","/tmp/perf-shop-backup.tar.gz"],text=True))
                output.append({"name":label,"kind":"bulk","samples":[elapsed],"attempts":1,"failures":[],"bytes":len(result.stdout.encode()) if label=="backup_member_check" else 0})
            except Exception as exc:
                backup_ok=False; output.append({"name":label,"kind":"bulk","samples":[],"attempts":1,"failures":[{"status":None,"reason":str(exc)[:1200],"seconds":time.perf_counter()-step_start}],"bytes":0,"script_error":str(exc)})
                break
    if backup_selected:
        elapsed=time.perf_counter()-backup_start
        output.append({"name":"backup_staged_total","kind":"bulk","samples":[elapsed] if backup_ok else [],"attempts":1,"failures":[] if backup_ok else [{"status":None,"reason":"one or more backup steps failed","seconds":elapsed}],"bytes":backup_bytes})
    if backup_selected: subprocess.run(["docker","exec",db.db,"sh","-c","rm -rf /tmp/perf-shop-backup /tmp/perf-shop-backup.tar.gz"],check=False,capture_output=True)
    return output


def barcode_sql(barcodes):
    """Formats generated numeric item barcodes for a SQL IN list."""
    if not barcodes:
        return "NULL"
    if any(not re.fullmatch(r"\d+", barcode) for barcode in barcodes):
        raise ValueError("bulk import generated a nonnumeric barcode")
    return ",".join("'" + barcode + "'" for barcode in sorted(barcodes))


def cleanup_bulk_import(db, expected_barcodes):
    """Deletes imported rows by their actual generated barcodes, including after timeout."""
    barcode_list=barcode_sql(expected_barcodes)
    imported=db.sql(f"SELECT item_id,item_number FROM ospos_items WHERE item_number IN ({barcode_list})")
    ids=",".join(str(int(item_id)) for item_id,_ in imported) or "NULL"
    db.sql(f"DELETE FROM ospos_audit_log WHERE record_type='item' AND record_id IN ({ids}); "
           f"DELETE FROM ospos_inventory WHERE trans_items IN ({ids}); "
           f"DELETE FROM ospos_item_quantities WHERE item_id IN ({ids}); "
           f"DELETE FROM ospos_items_taxes WHERE item_id IN ({ids}); "
           f"DELETE FROM ospos_items WHERE item_id IN ({ids});")


def copy_uploads(app, database):
    """Copies the app upload tree into disposable database-container backup storage."""
    source=subprocess.run(["docker","exec",app,"tar","-cf","-","-C","/app/public/uploads","."],capture_output=True,timeout=900)
    if source.returncode: raise RuntimeError((source.stderr or b"uploads archive failed").decode("utf8","replace")[-1000:])
    copied=subprocess.run(["docker","exec","-i",database,"tar","-xf","-","-C","/tmp/perf-shop-backup/uploads"],input=source.stdout,capture_output=True,timeout=900)
    if copied.returncode: raise RuntimeError((copied.stderr or b"uploads copy failed").decode("utf8","replace")[-1000:])
    return copied


def selftest():
    """Checks workload construction, cleanup targeting, and probe-aware save dispatch."""
    assert any("summary_discounts" in x["name"] and x["path"].endswith("/complete/all/0") for x in report_actions("2026-12-30", (1,30), 1001, 101))
    assert due('<input name="amount_tendered" value="1,234.50">') == "1234.50"
    sample="# Time: 2026-12-30T09:00:00Z\n# Query_time: 0.125 Lock_time: 0.001 Rows_sent: 1 Rows_examined: 7\nSET timestamp=1; SELECT * FROM ospos_items WHERE item_id=4;\n"
    parsed=parse_slow_log(sample)
    assert len(parsed)==1 and parsed[0]["seconds"]==0.125 and parsed[0]["rows_examined"]==7
    try: raise RuntimeError("expected")
    except RuntimeError as exc: error=script_failure("selftest","page",exc)
    assert not error["samples"] and error["script_error"]=="expected"
    assert len(report_actions("2026-12-30", (1,30), 1001, 101)) > 50
    daily=daily_actions("2026-12-29",[("name","209933000001",1)],100,1,1001,101,"209933")
    assert any(a["name"]=="sale_search_barcode_part" and "209933" in a["path"] for a in daily)
    assert any(a["name"]=="item_form_save" and a.get("save_same_form") for a in daily)
    codes=[f"209933{i:06d}" for i in range(20)]
    assert sale_repeat_barcode(codes, 5, "restaurant") == codes[7]
    assert sale_repeat_barcode(codes, 5, "shop") == codes[5]
    receiving_page='<div data-currency="LBP"></div><input name="receiving_quantity" form="cart_1" value="4">'
    receiving=receiving_edit_data(receiving_page, 17)
    assert receiving["currency"] == "LBP" and receiving["receiving_quantity"] == "4"
    assert "IN ('209933000001','209933000002')" in "IN (" + barcode_sql({"209933000002", "209933000001"}) + ")"
    assert barcode_sql(set()) == "NULL"
    try:
        barcode_sql({"bad'barcode"})
        raise AssertionError("invalid generated barcode should be rejected")
    except ValueError:
        pass
    class CleanupDatabase:
        """Captures selected and deleted rows for bulk cleanup assertions."""
        def __init__(self):
            self.statements=[]
        def sql(self, statement):
            """Returns sparse imported IDs for the select and records cleanup SQL."""
            self.statements.append(statement)
            if statement.startswith("SELECT item_id,item_number"):
                return [(5011,"209933000001"),(5014,"209933000002")]
            return []
    cleanup_db=CleanupDatabase()
    cleanup_bulk_import(cleanup_db,{"209933000001","209933000002"})
    cleanup_statement=cleanup_db.statements[-1]
    assert cleanup_statement.count("IN (5011,5014)") == 5
    assert "BETWEEN" not in cleanup_statement
    class SaveSession:
        """Captures form preparation and timed request dispatch for the self-test."""
        def __init__(self):
            self.calls=[]
            self.response='{"success":true}'
            self.shop=type("Shop",(),{"port":80})()
            self.cookies={}
            self.conn=None
        def get(self, path):
            """Returns a minimal item form and records its untimed GET."""
            self.calls.append(("GET",path))
            return '<form id="item_form" action="/items/save"><input name="name" value="Sample"></form>'
        def raw(self, method, path, data, **kwargs):
            """Records the normal timed dispatch and returns a successful save."""
            self.calls.append((method,path,data,kwargs))
            return 200,"",self.response
    save_session=SaveSession()
    prepared=prepare_save(save_session,{**action("save","page","/items/view/4"),"save_same_form":True})
    assert save_session.calls == [("GET","/items/view/4")]
    assert prepared["method"] == "POST" and prepared["path"] == "/items/save" and prepared["verify_save"]
    assert dispatch(save_session,prepared)[0] == 200
    assert save_session.calls[-1][0:2] == ("POST","/items/save")
    verified=measure(save_session,{**prepared,"verify_save":True},1)
    assert verified["samples"] and not verified["failures"]
    save_session.response='{"success":false}'
    rejected=measure(save_session,prepared,1)
    assert not rejected["samples"] and rejected["failures"]
    assert all("attempts" in script_failure("x","page","fault") and "failures" in script_failure("x","page","fault") for _ in (0,))
    assert len((10,25,50,100,150,200,400))==7
    print("selftest: plan, line workload, bulk cleanup targeting, save dispatch, and probe verification passed")


def main():
    """Runs one selected group and writes measurements with machine context."""
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--group",choices=("daily","lines","reports","bulk"),default="daily")
    parser.add_argument("--repeat",type=int,default=5); parser.add_argument("--name",default="")
    parser.add_argument("--set",default="trial")
    parser.add_argument("--profile",action="store_true"); parser.add_argument("--only",default="")
    parser.add_argument("--spans",default="day,month",help="report spans: day,month,year")
    parser.add_argument("--selftest",action="store_true"); args=parser.parse_args()
    if args.selftest: selftest(); return
    if args.repeat<1: parser.error("--repeat must be at least 1")
    if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,79}",args.name or "trial"): parser.error("--name must be a simple filename component")
    if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,79}",args.set): parser.error("--set must be a simple label")
    spans_map={"day":1,"month":30,"year":365}
    spans=tuple(spans_map[s] for s in args.spans.split(",") if s in spans_map)
    if args.group=="reports" and not spans: parser.error("--spans must include day, month or year")
    target=shop()
    from lib import Session
    start_note=load_note(); start_data=data_size(target)
    cpu_quota,cpu_period=(int(v) for v in start_note["pod"]["cpu_max"].split())
    cpu_count=cpu_quota/cpu_period
    mem_bytes=int(start_note["pod"]["limit"])
    machine_profile=f"cpus={cpu_count:g} memory={mem_bytes//1048576}m"
    items=target.sql("SELECT name,item_number,item_id FROM ospos_items WHERE deleted=0 ORDER BY item_id")
    if not items: raise RuntimeError("No items are available in perf shop")
    today=str(target.one("SELECT COALESCE(MAX(DATE(sale_time)), CURDATE()-INTERVAL 1 DAY) FROM ospos_sales WHERE sale_status=0 AND sale_time < CURDATE()") or (date.today()-timedelta(days=1)).isoformat())
    sale_id=int(target.one(f"SELECT s.sale_id FROM ospos_sales s JOIN ospos_sales_items i ON i.sale_id=s.sale_id WHERE s.sale_status=0 AND s.sale_type<>4 AND s.sale_time < '{today}' AND i.quantity_purchased>0 AND s.sale_id NOT IN (SELECT return_sale_id FROM ospos_sales_items WHERE return_sale_id IS NOT NULL) GROUP BY s.sale_id ORDER BY ABS(DATEDIFF(s.sale_time,'{date.fromisoformat(today)-timedelta(days=30)}')),s.sale_id LIMIT 1") or 0)
    if not sale_id: raise RuntimeError("No completed positive-quantity non-return sale exists around 30 days before the fixed report date")
    customer_id=int(target.one("SELECT MIN(person_id) FROM ospos_customers WHERE deleted=0 AND person_id IN (SELECT customer_id FROM ospos_sales WHERE customer_id IS NOT NULL)") or 1001)
    employee_id=int(target.one("SELECT person_id FROM ospos_employees WHERE username='reg1'") or 101)
    barcodes=list(dict.fromkeys(r[1] for r in items if r[1]))[:410]
    if args.group=="lines" and len(barcodes)<410: raise RuntimeError(f"line measurements need at least 410 distinct barcodes; found {len(barcodes)}")
    all_actions=[]; script_errors=[]
    if args.group=="daily": plan=daily_actions(today,items,int(start_data["items"]),sale_id,customer_id,employee_id,barcodes[0][:6])
    elif args.group=="reports": plan=report_actions(today,spans,customer_id,employee_id)
    else: plan=[]
    prefixes=tuple(p for p in args.only.split(",") if p)
    if plan and prefixes: plan=[x for x in plan if any(p in x["name"] for p in prefixes)]
    if args.group in ("daily","reports"):
        sessions={}
        login=Session(target,"owner")
        login_result=sign_in(login)
        all_actions.append(login_result)
        if login_result.get("script_error"): script_errors.append(login_result)
        print(f"sign_in: {statistics.median(login_result['samples']):.3f}s" if login_result["samples"] else "sign_in: failed",flush=True)
        print("customers: unmeasured: no such page",flush=True)
        report_end=today
        for item in plan:
            date_match=re.search(r"_(\d+)$",item["name"])
            if args.group=="reports" and date_match:
                days=int(date_match[1]); first=(date.fromisoformat(report_end)-timedelta(days=days-1)).isoformat()
                item["span_counts"]=period_counts(target,first,report_end)
            user=item["user"]
            if user not in sessions: sessions[user]=Session(target,user).login()
            if item["name"]=="sale_return_open":
                result=measure_return(sessions[user],sale_id)
            else:
                result=measure(sessions[user],item,args.repeat)
            if args.profile and not result.get("script_error"):
                try:
                    prof=profile_return(target,sessions[user],sale_id) if item["name"]=="sale_return_open" else profile_request(target,sessions[user],item,args.repeat)
                    prof["diagnostic_seconds"]=sum(prof.get("samples",[])); prof["samples"]=[]
                    result["profile_run"]=prof
                except Exception as exc: result["diagnosis_error"]=str(exc)
            all_actions.append(result)
            if result.get("script_error"): script_errors.append(result)
            print(f"{result['name']}: {result.get('status')} {statistics.median(result['samples']):.3f}s" if result["samples"] else f"{result['name']}: FAILED {result.get('script_error') or result.get('failures')}",flush=True)
    elif args.group=="lines":
        session=Session(target,"reg1").login()
        try: line_actions(session,target,barcodes,(10,25,50,100,150,200,400),machine_profile,prefixes,all_actions)
        except Exception as exc: all_actions.append(script_failure("lines","page",exc)); script_errors.append(all_actions[-1])
    else:
        session=Session(target,"owner").login()
        try: bulk_actions(target,session,items,machine_profile,prefixes,all_actions)
        except Exception as exc: all_actions.append(script_failure("bulk","bulk",exc)); script_errors.append(all_actions[-1])
    end_note=load_note(); filename=args.name or time.strftime("server-%Y%m%d-%H%M%S")
    for result in all_actions:
        result.setdefault("attempts",len(result.get("samples",[]))+len(result.get("failures",[])))
        result.setdefault("failures",[])
        result.setdefault("bytes",0)
    settings={"image":start_note.get("image"),"max_heap_table_size":target.one("SELECT @@GLOBAL.max_heap_table_size"),"innodb_buffer_pool_size":target.one("SELECT @@GLOBAL.innodb_buffer_pool_size"),"till_layout":target.one("SELECT value FROM ospos_app_config WHERE `key`='till_layout'"),"active_items":int(target.one("SELECT COUNT(*) FROM ospos_items WHERE deleted=0") or 0)}
    record={"at":now(),"kind":"server","name":filename,"set":args.set,"profile":machine_profile,"settings":settings,"data_size":start_data,"machine_start":start_note,"machine_end":end_note,"actions":all_actions,"diagnosis_requested":args.profile,"notes":["first samples are warm"]}
    write_json(RESULTS/f"{filename}.json",record)
    print(f"{args.group}: {len(all_actions)} actions -> results/{filename}.json",flush=True)
    if script_errors:
        for result in script_errors: print(("SCRIPT ERROR: "+result["script_error"]).upper(),file=sys.stderr)
        raise SystemExit(1)


if __name__=="__main__":
    main()
