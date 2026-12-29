"""Puts the settings of settings.tsv, the staff, the merchants and the expense kinds in an empty audit shop (SQL, set-up data only)."""
import sys
from lib import CONF, HERE, Shop, shop_name

STAFF = [(11, "مالك", "التدقيق", "owner"), (12, "كاشير", "أول", "cashier1"), (13, "كاشير", "ثاني", "cashier2"), (14, "كاشير", "ثالث", "cashier3"), (15, "كاشير", "رابع", "cashier4"), (16, "أمين", "المخزن", "keeper")]
MERCHANTS = [(31, "سوق الجملة"), (32, "Bekaa Dairy"), (33, "شركة المشروبات"), (34, "Levant Foods SARL"), (35, "مؤسسة النور للتجارة"), (36, "Cedar Snacks"), (37, "مطاحن الشمال"), (38, "CleanHome Trading")]
EXPENSES = [(1, "كهرباء ومولد"), (2, "إيجار"), (3, "رواتب"), (4, "نقل وتوصيل"), (5, "تنظيف"), (6, "صيانة"), (7, "أكياس وقرطاسية")]
# Different from settings.tsv: only so that quiet hours between two simulated sales do not sign the cashier out. The app takes 1 to 480 minutes and falls back to 10 for anything else.
EXTRA = {"idle_sign_out_minutes": "480"}

def q(v):
    """Quotes a value for SQL."""
    return "'" + str(v).replace("\\", "\\\\").replace("'", "''") + "'"

def main(shop):
    """Fills an empty shop. The admin must have signed in once, because the others get the same password."""
    rows = [l.split("\t")[:2] for l in open(f"{HERE}/{CONF['SETTINGS']}", encoding="utf8").read().split("\n") if l and l[0] != "#"]
    cfg = {**dict(rows), **EXTRA}
    s = ["SET NAMES utf8mb4;", "REPLACE INTO ospos_app_config(`key`,value) VALUES " + ",".join(f"({q(k)},{q(v)})" for k, v in cfg.items()) + ";"]
    s.append("UPDATE ospos_employees SET language='english', language_code='en' WHERE person_id=1;")
    for i, a, b, u in STAFF:
        s.append(f"INSERT INTO ospos_people(person_id,first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments) VALUES ({i},{q(a)},{q(b)},'','','','','','','','','');")
        s.append(f"INSERT INTO ospos_employees(username,password,person_id,hash_version,language,language_code) SELECT {q(u)},password,{i},hash_version,'arabic','ar-LB' FROM ospos_employees WHERE person_id=1;")
    grant = lambda ids, perms: f"INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT g.permission_id,e.person_id,g.menu_group FROM ospos_grants g, ospos_employees e WHERE g.person_id=1 AND e.person_id IN ({ids}) AND {perms};"
    s.append(grant("11", "g.permission_id NOT IN ('config','taxes','attributes')"))
    s.append(grant("12,13,14,15", "g.permission_id IN ('home','sales','sales_stock','sales_give_discount','sales_return_items','sales_return_no_receipt','reports','reports_sales')"))
    s.append(grant("16", "g.permission_id IN ('home','receivings','receivings_stock','items','items_stock','suppliers','expenses','expenses_categories')"))
    for i, n in MERCHANTS:
        s.append(f"INSERT INTO ospos_people(person_id,first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments) VALUES ({i},{q(n)},'','','','','','','','','','');INSERT INTO ospos_suppliers(person_id,company_name,agency_name,account_number,category,deleted) VALUES ({i},{q(n)},'',NULL,0,0);")
    for i, n in EXPENSES:
        s.append(f"INSERT INTO ospos_expense_categories(expense_category_id,category_name,category_description,deleted) VALUES ({i},{q(n)},'',0);")
    shop.sql("\n".join(s))
    import subprocess
    subprocess.run(["docker", "exec", shop.app, "sh", "-c", "find /app/writable/cache -mindepth 1 -not -name index.html -delete"], check=True)

if __name__ == "__main__":
    main(Shop(shop_name(sys.argv)))
