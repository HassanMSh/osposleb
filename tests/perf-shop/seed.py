"""Creates repeatable performance data and app-made sale and delivery templates."""
import argparse
import json
import random
import re
import sys
import time
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from common import DATA, data_size, shop, write_json

sys.path.insert(0, str(HERE.parent / "audit-shop"))
from lib import Refused, Session

GENERIC = ["خبز عربي", "لبنة بلدية", "زيتون أخضر", "أرز مصري", "سكر أبيض", "ملح بحري", "عدس أحمر", "برغل ناعم", "حمص حب", "طحين أبيض", "زعتر", "سماق", "محارم ورقية", "سائل جلي", "مسحوق غسيل", "أكياس نفايات", "شمع", "بطاريات", "معكرونة", "شاي أسود", "قهوة مطحونة", "دبس رمان", "طحينة", "مربى مشمش", "عسل", "جبنة عكاوي", "حليب كامل الدسم", "عصير برتقال", "مياه معدنية", "شوكولا بالبندق"]
SIZES = ["", " 100g", " 250g", " 500g", " 1kg", " 330ml", " 1L", " 1.5L", " ×6", " 2kg"]
CATS = ["مشروبات", "ألبان وأجبان", "سكاكر وشوكولا", "تسالي", "مونة وحبوب", "معلبات وصلصات", "لحوم وأسماك", "عناية وتنظيف", "متفرقات", "مخبوزات", "مياه", "قهوة وشاي", "عصائر", "مكسرات", "منظفات", "ورقيات", "معلبات", "بهارات", "زيوت", "مجمدات", "أدوات منزلية", "مستلزمات أطفال", "عناية شخصية", "أعلاف", "قرطاسية"]


def q(value):
    """Quotes a value for a MariaDB string literal."""
    return "'" + str(value).replace("\\", "\\\\").replace("'", "''") + "'"


def sql(db, statement):
    """Runs one or more SQL statements against the dedicated perf shop."""
    db.sql("SET NAMES utf8mb4;\n" + statement)


def analyze(db):
    """Analyzes the tables used by the seed steps and prints exact counts."""
    tables = ("items", "item_quantities", "inventory", "item_offers", "item_barcodes", "customers", "sales", "sales_items", "sales_payments", "sales_items_taxes", "sales_taxes", "receivings", "receivings_items")
    sql(db, "ANALYZE TABLE " + ",".join("ospos_" + t for t in tables) + ";")
    counts = {t: int(db.one("SELECT COUNT(*) FROM ospos_" + t)) for t in tables}
    print("MB " + " ".join(f"{r[0][6:]}={r[1]}" for r in db.sql("SELECT table_name,ROUND((data_length+index_length)/1048576) m FROM information_schema.tables WHERE table_schema='ospos' ORDER BY data_length+index_length DESC LIMIT 6")), flush=True)
    print("counts " + " ".join(f"{k}={v}" for k, v in counts.items()), flush=True)


def base(db):
    """Installs audit settings, Arabic cashier and keeper accounts, merchants and customers once."""
    audit_exists = db.one("SELECT COUNT(*) FROM ospos_employees WHERE username='reg1'") != "0" or db.one("SELECT COUNT(*) FROM ospos_people WHERE person_id=11") != "0"
    import setup
    if not audit_exists:
        setup.main(db)
    # The audit's staff are replaced by the benchmark's independently signed-in accounts.
    # Existing setup users are retained; the new accounts copy admin's password and granted roles.
    statements = []
    for i in range(101, 121):
        user = f"reg{i - 100}" if i <= 116 else f"keeper{i - 116}"
        first, last = ("كاشير", f"{i - 100:02d}") if i <= 116 else ("أمين", f"{i - 116:02d}")
        statements.append(f"INSERT IGNORE INTO ospos_people(person_id,first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments) VALUES ({i},{q(first)},{q(last)},'','','','','','','','','');")
        statements.append(f"INSERT INTO ospos_employees(username,password,person_id,hash_version,language,language_code) SELECT {q(user)},password,{i},hash_version,'arabic','ar-LB' FROM ospos_employees WHERE person_id=1 AND NOT EXISTS (SELECT 1 FROM ospos_employees WHERE username={q(user)});")
        groups = "('home','sales','sales_stock','sales_give_discount','sales_return_items','sales_return_no_receipt','reports','reports_sales')" if user.startswith("reg") else "('home','receivings','receivings_stock','items','items_stock','suppliers','expenses','expenses_categories')"
        statements.append(f"INSERT IGNORE INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,{i},menu_group FROM ospos_grants WHERE person_id=1 AND permission_id IN {groups};")
    statements.append("INSERT IGNORE INTO ospos_people(person_id,first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments) SELECT 1000+seq,CONCAT('زبون ',LPAD(seq,3,'0')),'','','','','','','','','','' FROM seq_1_to_200 seq;")
    statements.append("INSERT IGNORE INTO ospos_customers(person_id,company_name,account_number,taxable,tax_id,sales_tax_code_id,package_id,points,deleted,discount,discount_type,date,employee_id,consent) SELECT 1000+seq,'',NULL,1,'',NULL,NULL,0,0,0,0,NOW(),1,0 FROM seq_1_to_200 seq;")
    for person_id, company in setup.MERCHANTS:
        statements.append(f"INSERT IGNORE INTO ospos_people(person_id,first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments) VALUES ({person_id},{q(company)},'','','','','','','','','','');")
        statements.append(f"INSERT IGNORE INTO ospos_suppliers(person_id,company_name,agency_name,account_number,category,deleted) VALUES ({person_id},{q(company)},'',NULL,0,0);")
    sql(db, "\n".join(statements))
    print("base: " + ("audit setup skipped; " if audit_exists else "audit setup installed; ") + "ensured 20 Arabic accounts and 200 customers", flush=True)


def ean(value):
    """Returns a valid EAN-13 barcode for a six-digit local prefix and sequence."""
    stem = f"209922{value:06d}"
    check = (-sum(int(c) * (3 if i % 2 else 1) for i, c in enumerate(stem))) % 10
    return stem + str(check)


def ean_sql(prefix):
    """Builds a set-based EAN-13 expression for one six-digit barcode prefix."""
    stem = f"LPAD({prefix}000000+seq,12,'0')"
    weighted = " + ".join(f"CAST(SUBSTRING({stem},{i},1) AS UNSIGNED)*{3 if (i-1)%2 else 1}" for i in range(1, 13))
    return f"CONCAT({stem},MOD(10-MOD(({weighted}),10),10))"


def items(db, target):
    """Adds distinct CSV-shaped items, stock, box offers and extra barcodes using sequence inserts."""
    current = int(db.one("SELECT COUNT(*) FROM ospos_items"))
    missing = max(0, target - current)
    if not missing:
        print(f"items: already {current}", flush=True)
        return
    start = int(db.one("SELECT COALESCE(MAX(item_id),0)+1 FROM ospos_items"))
    # EAN check digits are computed set-wise from the 12-digit numeric stem.
    barcode = ean_sql(209922)
    box_barcode = ean_sql(209955)
    offer_barcode = ean_sql(209966)
    extra_barcode = ean_sql(209977)
    cases = "CASE MOD(seq-1,30) " + " ".join(f"WHEN {i} THEN {q(n)}" for i, n in enumerate(GENERIC)) + " END"
    size = "CASE MOD(FLOOR((seq-1)/30),10) " + " ".join(f"WHEN {i} THEN {q(v)}" for i, v in enumerate(SIZES)) + " END"
    cat = "CASE MOD(seq-1,25) " + " ".join(f"WHEN {i} THEN {q(CATS[i])}" for i in range(25)) + " END"
    stock, shift = 100000, start - 1 - current   # item_id = running number + shift
    source = f"(SELECT seq+{current} AS seq FROM seq_1_to_{missing}) seq"
    sql(db, f"""
SET SESSION foreign_key_checks=0; SET SESSION unique_checks=0;
INSERT INTO ospos_items(name,category,supplier_id,item_number,description,cost_price,unit_price,reorder_level,receiving_quantity,item_id,pic_filename,allow_alt_description,is_serialized,deleted,stock_type,item_type,tax_category_id,taxable,tax_exemption_reason,qty_per_pack,pack_name,low_sell_item_id,hsn_code,creation_date,expiry_date,reminder_date,show_in_quick_categories)
SELECT CONCAT({cases},{size},' #',LPAD(seq,6,'0')), {cat}, 31+MOD(seq-1,8), {barcode}, '', 0.50+MOD(seq,4000)/100, 0.75+MOD(seq*17,9000)/100, 10,1,seq+{shift},NULL,0,0,0,0,0,NULL,IF(MOD(seq,4)=0,0,1),'exempt',1,'Each',seq+{shift},'',NULL,NULL,NULL,seq<=100 FROM {source};
INSERT INTO ospos_item_quantities(item_id,location_id,quantity) SELECT seq+{shift},1,{stock} FROM {source};
INSERT INTO ospos_inventory(trans_items,trans_user,trans_date,trans_comment,trans_location,trans_inventory) SELECT seq+{shift},1,NOW(),'Quantity Imported from CSV',1,{stock} FROM {source};
INSERT INTO ospos_item_offers(item_id,box_kind,quantity,price,box_cost,offer_number,show_in_quick,deleted)
SELECT seq+{shift},IF(MOD(seq,2)=0,'box','olba'),6,ROUND((0.75+MOD(seq*17,9000)/100)*6*0.95,2),ROUND((0.50+MOD(seq,4000)/100)*6,2),{box_barcode},0,0 FROM {source} WHERE MOD(seq,7)=0;
INSERT INTO ospos_item_offers(item_id,box_kind,quantity,price,box_cost,offer_number,show_in_quick,deleted)
SELECT seq+{shift},NULL,3,ROUND((0.75+MOD(seq*17,9000)/100)*3*0.90,2),ROUND((0.50+MOD(seq,4000)/100)*3,2),{offer_barcode},0,0 FROM {source} WHERE MOD(seq,20)=0;
INSERT INTO ospos_item_barcodes(item_id,barcode) SELECT seq+{shift},{extra_barcode} FROM {source} WHERE MOD(seq,20)=0;
SET SESSION foreign_key_checks=1; SET SESSION unique_checks=1;
""")
    print(f"items: added {missing}, total {current+missing}", flush=True)


def menu(db, count):
    """Sets restaurant menu visibility and keeps offer visibility with its item."""
    if count != "all" and (not str(count).isdigit() or int(count) < 1):
        raise ValueError("--menu must be a positive item count or all")
    total = int(db.one("SELECT COUNT(*) FROM ospos_items"))
    if not menu_count_valid(count, total):
        raise ValueError("--menu exceeds the catalogue size")
    active = "1=1" if count == "all" else f"item_id IN (SELECT item_id FROM (SELECT item_id FROM ospos_items ORDER BY item_id LIMIT {int(count)}) visible)"
    sql(db, f"UPDATE ospos_items SET deleted=IF({active},0,1);")
    sql(db, f"UPDATE ospos_item_offers o JOIN ospos_items i ON i.item_id=o.item_id SET o.deleted=i.deleted;")


def amount_due(page):
    """Reads the till's tender amount from its payment form."""
    tag = re.search(r'<input[^>]*name="amount_tendered"[^>]*>', page)
    if not tag:
        raise Refused("sale page has no amount_tendered")
    value = re.search(r'value="([^"]*)"', tag[0])
    return value[1] if value else "0"


CODES = []


def template_codes(db):
    """Returns the barcodes of the first 1,000 items, read from the shop once."""
    if not CODES:
        CODES.extend(row[0] for row in db.sql("SELECT item_number FROM ospos_items ORDER BY item_id LIMIT 1000"))
    return CODES


def finish_sale(session, count, rng):
    """Scans a realistic basket, applies occasional discount and finishes its sale."""
    page = ""
    for code in rng.sample(template_codes(session.shop), count):
        for _ in range(2 if rng.random() < .2 else 1):
            page = session.post("/sales/add", {"item": code})
    if rng.random() < .10:
        page = session.post("/sales/setSaleDiscount", {"sale_discount": 5, "sale_discount_type": 0})
    page = session.post("/sales/addPaymentAndComplete", {"amount_tendered": amount_due(page)})
    match = re.search(r'id="sale_id">[^<]*?(\d+)\s*</div>', page)
    if not match:
        raise Refused("finished sale response did not contain a receipt number")
    return int(match[1])


def finish_delivery(session, count, rng):
    """Creates a delivery with scanned items and completes it through the receiving controller."""
    session.post("/receivings/changeMode", {"mode": "receive"})
    session.post("/receivings/setSupplier", {"supplier_id": rng.randint(31, 38)})
    page = ""
    for code in rng.sample(template_codes(session.shop), count):
        page = session.post("/receivings/add", {"item": code})
    page = session.post("/receivings/complete", {"payment_type": "Cash", "amount_tendered": ""})
    match = re.search(r'id="sale_id">[^<]*?RECV (\d+)', page)
    if not match:
        raise Refused("finished delivery response did not contain a receiving number")
    return int(match[1])


def finish_return(session, sale_id):
    """Returns one app-made receipt through the return mode and completes its refund."""
    session.post("/sales/changeMode", {"mode": "return"})
    page = session.post("/sales/add", {"item": f"POS {sale_id}"})
    page = session.post("/sales/addPaymentAndComplete", {"amount_tendered": amount_due(page)})
    match = re.search(r'id="sale_id">[^<]*?(\d+)\s*</div>', page)
    if not match:
        raise Refused("finished return response did not contain a receipt number")
    session.post("/sales/changeMode", {"mode": "sale"})
    return int(match[1])


def templates(db):
    """Creates 300 app sales and 40 app deliveries using four register and one keeper account."""
    path = DATA / "templates.json"
    if path.exists():
        existing = json.loads(path.read_text(encoding="utf8"))
        if existing.get("shop_mark") != shop_mark(db):
            raise RuntimeError("templates.json belongs to another shop; move it aside before creating templates")
        print("templates: existing data/templates.json; skipped", flush=True)
        return
    first_ids = [int(r[0]) for r in db.sql("SELECT item_id FROM ospos_items ORDER BY item_id LIMIT 1000")]
    if len(first_ids) < 1000:
        raise RuntimeError("run items with at least 1000 items before templates")
    rng = random.Random(20261230)
    template_codes(db)  # Fill the shared list before worker threads start.
    start_time = time.time()
    results = {"sales": [], "returns": [], "deliveries": []}
    def register(index):
        """Signs in a unique cashier and builds that cashier's assigned sales."""
        session = Session(db, f"reg{index+1}").login()
        local = random.Random(20261230 + index)
        output = []
        for n in range(index, 300, 4):
            lines = min(40, max(1, round(local.expovariate(1/6))))
            output.append(finish_sale(session, lines, local))
            if n % 40 == 0:
                print(f"templates: sales {n+1}/300", flush=True)
        return output
    with ThreadPoolExecutor(max_workers=4) as pool:
        for batch in pool.map(register, range(4)):
            results["sales"].extend(batch)
    # Return 5% of the app-made sales by receipt, using the same register accounts.
    session = Session(db, "reg1").login()
    results["returns"] = [finish_return(session, source) for source in results["sales"][:15]]
    print("templates: returns 15/15", flush=True)
    keeper = Session(db, "keeper1").login()
    for i in range(40):
        lines = min(60, max(5, round(rng.gauss(25, 8))))
        results["deliveries"].append(finish_delivery(keeper, lines, rng))
        if i % 10 == 9:
            print(f"templates: deliveries {i+1}/40", flush=True)
    write_json(path, {"sales": results["sales"], "returns": results["returns"], "deliveries": results["deliveries"], "shop_mark": shop_mark(db), "made_at": datetime.now(timezone.utc).isoformat()})
    print(f"templates: saved ids, {round(time.time()-start_time,1)}s", flush=True)


def shop_mark(db):
    """Builds a stable identity from the configured shop and the time its database was made."""
    target_info = __import__("common").target()
    created = db.one("SELECT COALESCE(MIN(create_time),'unknown') FROM information_schema.tables WHERE table_schema='ospos'")
    return f"{target_info['project']}:{created}"


KINDS = {"sales": ("sales", "sale_id", "sales_items", 300), "deliveries": ("receivings", "receiving_id", "receivings_items", 8)}
BATCH = 20000


def sources(kind, db=None):
    """Returns the numbers of the app-made documents, returns after the sales they belong to."""
    meta = json.loads((DATA / "templates.json").read_text(encoding="utf8"))
    if db is not None and meta.get("shop_mark") != shop_mark(db):
        raise RuntimeError("templates.json belongs to another shop")
    return meta["sales"] + meta["returns"] if kind == "sales" else meta["deliveries"]


def columns(db, table, without=()):
    """Returns the column names of a table, without the named ones."""
    return [r[0] for r in db.sql(f"SELECT column_name FROM information_schema.columns WHERE table_schema='ospos' AND table_name='ospos_{table}' ORDER BY ordinal_position") if r[0] not in without]


def clone(db, kind, target):
    """Copies the app-made documents until the shop holds the target number.

    All copies are made again each time, so the newest sale is always from yesterday.
    Each copy sells other items than its original. Prices stay those of the original line.
    """
    table, key, lines, per_day = KINDS[kind]
    src = sources(kind, db); n = len(src); top = max(src); word = "POS" if kind == "sales" else "RECV"
    if kind == "deliveries" and db.one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='ospos' AND table_name='ospos_audit_log'") != "0":
        sql(db, delivery_audit_cleanup_sql(top))
    sql(db, f"DELETE FROM ospos_inventory WHERE trans_comment LIKE '{word} %' AND CAST(SUBSTRING(trans_comment,{len(word) + 2}) AS UNSIGNED)>{top};")
    sql(db, "SET SESSION foreign_key_checks=0;" + "".join(f"DELETE FROM ospos_{t} WHERE {key}>{top};" for t in ([lines, "sales_payments", "sales_items_taxes", "sales_taxes", table] if kind == "sales" else [lines, table])))
    add = max(0, target - int(db.one(f"SELECT COUNT(*) FROM ospos_{table}")))
    first = int(db.one(f"SELECT COALESCE(MAX({key}),{top})+1 FROM ospos_{table}"))
    low, high = (int(v) for v in db.sql("SELECT MIN(item_id),MAX(item_id) FROM ospos_items")[0]); span = high - low + 1
    if span != int(db.one("SELECT COUNT(*) FROM ospos_items")):
        raise RuntimeError("Item numbers have gaps, so copies could point at missing items")
    item = lambda c: f"{low}+MOD({c}-{low}+7919*(k.k DIV {n}),{span})"   # one step per round, so a return keeps the items of its sale
    key_time = "sale_time" if kind == "sales" else "receiving_time"
    late = f"({add}-1-k.k)"   # 0 is the newest copy, yesterday evening
    when = f"DATE_SUB(DATE(NOW()+INTERVAL 2 HOUR),INTERVAL 1+FLOOR({late}/{per_day}) DAY)+INTERVAL 22*3600-1-FLOOR(MOD({late},{per_day})*50400/{per_day}) SECOND"
    def copy(name, given, without=()):
        """Builds the copy of one table. `given` holds the columns that must differ."""
        cols = columns(db, name, without)
        return f"INSERT INTO ospos_{name}({','.join(cols)}) SELECT {','.join(given.get(c, 't.' + c) for c in cols)} FROM k JOIN ospos_{name} t ON t.{key}=k.src;"
    new = f"{first}+k.k"
    for start in range(0, max(0, add), BATCH):
        size = min(BATCH, add - start); lo, hi = first + start, first + start + size - 1
        step = f"""SET SESSION foreign_key_checks=0, unique_checks=0;
CREATE TEMPORARY TABLE src(idx INT PRIMARY KEY, id INT, KEY(id));
INSERT INTO src VALUES {','.join(f'({i},{s})' for i, s in enumerate(src))};
CREATE TEMPORARY TABLE k(k INT PRIMARY KEY, src INT, KEY(src)) SELECT q.seq+{start}-1 AS k, src.id AS src FROM seq_1_to_{size} q JOIN src ON src.idx=MOD(q.seq+{start}-1,{n});
START TRANSACTION;
"""
        if kind == "sales":
            step += copy("sales", {"sale_id": new, "sale_time": when, "customer_id": "IF(MOD(k.k,20)=0,1001+MOD(k.k DIV 20,200),NULL)"})
            step += copy("sales_items", {"sale_id": new, "item_id": item("t.item_id"), "return_sale_id": f"(SELECT {first}+(k.k DIV {n})*{n}+o.idx FROM src o WHERE o.id=t.return_sale_id)"})
            step += copy("sales_items_taxes", {"sale_id": new, "item_id": item("t.item_id")})
            step += copy("sales_taxes", {"sale_id": new}, ("sales_taxes_id",))
            step += copy("sales_payments", {"sale_id": new, "payment_time": when + "-INTERVAL 2 HOUR"}, ("payment_id",))
            moved = "-l.quantity_purchased"
        else:
            step += copy("receivings", {"receiving_id": new, "receiving_time": when, "supplier_id": "31+MOD(k.k,8)"})
            step += copy("receivings_items", {"receiving_id": new, "item_id": item("t.item_id")})
            moved = "l.quantity_purchased*l.receiving_quantity"
        clock = "sale_time" if kind == "sales" else "receiving_time"
        step += f"INSERT INTO ospos_inventory(trans_items,trans_user,trans_date,trans_comment,trans_location,trans_inventory) SELECT l.item_id,d.employee_id,d.{clock},CONCAT('{word} ',d.{key}),l.item_location,{moved} FROM ospos_{table} d JOIN ospos_{lines} l ON l.{key}=d.{key} WHERE d.{key} BETWEEN {lo} AND {hi} ORDER BY d.{key},l.line;"
        if kind == "deliveries":
            if db.one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='ospos' AND table_name='ospos_audit_log'") != "0":
                audit_cols = columns(db, "audit_log", ("audit_id", "record_id"))
                fields = ["a." + col for col in audit_cols]
                step += f"INSERT INTO ospos_audit_log({','.join(audit_cols + ['record_id'])}) SELECT {','.join(fields)},d.receiving_id FROM ospos_audit_log a JOIN k ON a.record_id=k.src JOIN ospos_receivings d ON d.receiving_id={new} WHERE a.record_type='receiving';"
        step += "COMMIT;"
        sql(db, step)
        print(f"{kind}: {start + size}/{add} copied", flush=True)
    sql(db, f"ALTER TABLE ospos_{table} AUTO_INCREMENT={first + max(0, add)};")
    sql(db, "UPDATE ospos_item_quantities q JOIN (SELECT trans_items,trans_location,SUM(trans_inventory) s FROM ospos_inventory GROUP BY 1,2) i ON i.trans_items=q.item_id AND i.trans_location=q.location_id SET q.quantity=i.s;")
    meta_path = DATA / "templates.json"
    meta = json.loads(meta_path.read_text(encoding="utf8"))
    meta.setdefault("fixture_counts", {})[kind] = int(db.one(f"SELECT COUNT(*) FROM ospos_{table}"))
    write_json(meta_path, meta)


def full_round_available(first, last, source_count):
    """Says whether a complete copied block exists after the source documents."""
    return last >= first + source_count - 1


def fixture_count(meta, kind, live_count):
    """Uses a saved baseline count or falls back for older template metadata."""
    return int(meta.get("fixture_counts", {}).get(kind, live_count))


def menu_option_allowed(step):
    """Says whether the requested seed step accepts a restaurant menu option."""
    return step == "items"


def menu_count_valid(count, total):
    """Says whether an explicit menu size fits within the item catalogue."""
    return count == "all" or (str(count).isdigit() and 1 <= int(count) <= total)


def tax_line_join():
    """Builds the tax integrity query with sale, line and item identity."""
    return "SELECT COUNT(*) FROM ospos_sales_items_taxes t LEFT JOIN ospos_sales_items l ON l.sale_id=t.sale_id AND l.line=t.line AND l.item_id=t.item_id WHERE l.sale_id IS NULL"


def delivery_audit_cleanup_sql(top):
    """Builds deletion of audit entries attached to copied receiving IDs."""
    return f"DELETE FROM ospos_audit_log WHERE record_type='receiving' AND record_id>{int(top)};"


def amounts(page):
    """Returns every amount printed on a receipt, in order."""
    return re.findall(r"-?\d[\d,]*\.\d\d", re.sub(r"<[^>]+>", " ", page[page.index('id="receipt_wrapper"'):]))


def check(db):
    """Compares copies with the app-made originals. Stops with 1 when anything differs."""
    errors = []; rng = random.Random(7)
    for kind, (table, key, lines, _) in KINDS.items():
        src = sources(kind, db); first = max(src) + 1; last = int(db.one(f"SELECT MAX({key}) FROM ospos_{table}"))
        if not full_round_available(first, last, len(src)):
            errors.append(f"{kind}: fewer than one full round of copies, nothing compared"); continue
        blocks = (last - first + 1) // len(src); b = rng.randrange(blocks); lo = first + b * len(src)
        tables = {table: key, lines: f"{key},line"} | ({"sales_payments": f"{key},payment_type", "sales_items_taxes": f"{key},line,name", "sales_taxes": f"{key},name"} if kind == "sales" else {})
        free = {key, "item_id", "sale_time", "receiving_time", "payment_time", "payment_id", "sales_taxes_id", "customer_id", "supplier_id", "return_sale_id"}
        for name in tables:
            cols = columns(db, name, free)
            read = lambda ids: Counter((r[0], *r[1:]) for r in db.sql(f"SELECT {key},{','.join(cols)} FROM ospos_{name} WHERE {key} IN ({','.join(map(str, ids))})"))
            old = Counter({(src.index(int(r[0])), *r[1:]): c for r, c in read(src).items()}); new = Counter({(int(r[0]) - lo, *r[1:]): c for r, c in read(range(lo, lo + len(src))).items()})
            if old != new: errors.append(f"{name}: {sum(((old - new) + (new - old)).values())} rows of round {b} differ from their originals")
        repeated = db.one(f"SELECT COUNT(*) FROM (SELECT 1 FROM ospos_{lines} WHERE {key} BETWEEN {lo} AND {lo + len(src) - 1} GROUP BY {key},item_id HAVING COUNT(*)>1) x")
        if repeated != "0": errors.append(f"{lines}: {repeated} items twice in one document")
        clock = "sale_time" if kind == "sales" else "receiving_time"
        if db.one(f"SELECT COUNT(*) FROM ospos_{table} a JOIN ospos_{table} b ON b.{key}=a.{key}+1 WHERE a.{key} BETWEEN {first} AND {last - 1} AND a.{clock}>b.{clock}") != "0": errors.append(f"{table}: a later number has an earlier time")
        print(f"check: {kind} round {b + 1} of {blocks} compared, {len(src)} documents")
    bad = db.one("SELECT COUNT(*) FROM ospos_sales_items r LEFT JOIN ospos_sales_items o ON o.sale_id=r.return_sale_id AND o.line=r.return_line WHERE r.return_sale_id IS NOT NULL AND (o.sale_id IS NULL OR o.item_id<>r.item_id OR o.quantity_purchased<>-r.quantity_purchased)")
    if bad != "0": errors.append(f"returns: {bad} lines have a missing or mismatched source sale")
    bad = db.one(tax_line_join())
    if bad != "0": errors.append(f"tax rows: {bad} rows have no matching sale line")
    for word, table, key, moved in (("POS", "sales", "sale_id", "-quantity_purchased"), ("RECV", "receivings", "receiving_id", "quantity_purchased*receiving_quantity")):
        bad = db.one(f"SELECT COUNT(*) FROM (SELECT doc,item,SUM(n) d FROM (SELECT CAST(SUBSTRING(trans_comment,{len(word) + 2}) AS UNSIGNED) doc,trans_items item,trans_inventory n FROM ospos_inventory WHERE trans_comment REGEXP '^{word} [0-9]+$' UNION ALL SELECT l.{key},l.item_id,-1*({moved}) FROM ospos_{table}_items l JOIN ospos_{table} d ON d.{key}=l.{key}{' AND d.sale_status=0' if word == 'POS' else ''}) u GROUP BY doc,item HAVING d<>0) x")
        if bad != "0": errors.append(f"inventory: {bad} items of {table} differ between lines and movements")
    bad = db.one("SELECT COUNT(*) FROM ospos_item_quantities q LEFT JOIN (SELECT trans_items,trans_location,SUM(trans_inventory) s FROM ospos_inventory GROUP BY 1,2) i ON i.trans_items=q.item_id AND i.trans_location=q.location_id WHERE q.quantity<>IFNULL(i.s,0)")
    if bad != "0": errors.append(f"stock: {bad} items differ from their movements")
    src = sources("sales", db); first = max(src) + 1; owner = Session(db, "owner").login()
    if int(db.one("SELECT MAX(sale_id) FROM ospos_sales")) >= first + len(src):
        for i in rng.sample(range(len(src)), 3):
            if amounts(owner.get(f"/sales/receipt/{src[i]}")) != amounts(owner.get(f"/sales/receipt/{first + i}")): errors.append(f"receipt {first + i} prints other amounts than {src[i]}")
        print("check: 3 copied receipts opened in the app")
    if errors:
        print("check FAILED: " + "; ".join(errors)); raise SystemExit(1)
    print("check passed")


def main():
    """Parses the requested seed operation and runs it against a labelled perf shop."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("step", nargs="?", choices=("base", "items", "templates", "sales", "deliveries", "check", "reset"))
    parser.add_argument("count", nargs="?", type=int)
    parser.add_argument("--menu", metavar="N|all")
    parser.add_argument("--self-test", action="store_true")
    args = parser.parse_args()
    if args.self_test:
        if not full_round_available(101, 200, 100) or full_round_available(101, 199, 100):
            raise SystemExit("seed self-test failed: full round boundary")
        if menu_count_valid("all", 10) is False or not menu_count_valid("10", 10) or menu_count_valid("11", 10):
            raise SystemExit("seed self-test failed: menu size")
        if "AND l.item_id=t.item_id" not in tax_line_join() or "record_id>40" not in delivery_audit_cleanup_sql(40):
            raise SystemExit("seed self-test failed: tax item mapping or delivery audit cleanup")
        if fixture_count({"sales": [1]}, "sales", 5) != 5 or fixture_count({"fixture_counts": {"sales": 7}}, "sales", 5) != 7:
            raise SystemExit("seed self-test failed: saved and legacy fixture counts")
        if not menu_option_allowed("items") or menu_option_allowed("sales"):
            raise SystemExit("seed self-test failed: menu option scope")
        print("seed self-test passed")
        return
    if args.step is None:
        parser.error("step is required")
    if args.menu is not None and not menu_option_allowed(args.step):
        parser.error("--menu is only supported with items")
    if args.step in ("items", "sales", "deliveries") and (args.count is None or args.count < 0):
        parser.error(f"{args.step} requires a nonnegative target count")
    db = shop()
    before = data_size(db)
    start = time.perf_counter()
    if args.step == "base": base(db)
    elif args.step == "items":
        items(db, args.count)
        if args.menu is not None: menu(db, args.menu)
    elif args.step == "templates": templates(db)
    elif args.step in ("sales", "deliveries"): clone(db, args.step, args.count)
    elif args.step == "reset":
        meta = json.loads((DATA / "templates.json").read_text(encoding="utf8"))
        if meta.get("shop_mark") != shop_mark(db): raise RuntimeError("templates.json belongs to another shop")
        sales_count = fixture_count(meta, "sales", db.one("SELECT COUNT(*) FROM ospos_sales"))
        delivery_count = fixture_count(meta, "deliveries", db.one("SELECT COUNT(*) FROM ospos_receivings"))
        clone(db, "sales", sales_count); clone(db, "deliveries", delivery_count)
    else: check(db)
    if args.step != "check": analyze(db)
    print(f"{args.step}: {round(time.perf_counter()-start,1)}s; initial={before}", flush=True)


if __name__ == "__main__":
    main()
