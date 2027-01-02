"""Saves everything the shop shows and holds, to compare it before and after an update.
Usage: python3 snapshot.py take NAME DAY | diff NAME NAME     writes results/snap-NAME.json"""
import json, re, subprocess, sys
from datetime import date, timedelta
from lib import HERE, Session, Shop, at

def clean(h):
    """The visible words and data of a page, without what changes on each request."""
    h = re.sub(r'<(link|meta)[^>]*>|<input type="hidden" name="csrf[^>]*>|<style.*?</style>', " ", h, flags=re.S)
    rows = re.findall(r"\b(?:data|detail_data|details_data)\s*[:=]\s*([\[{].*?[\]}])(?:;|,?\s*\n)", h, re.S)
    typed = re.findall(r'<input[^>]*name="[^"]*"[^>]*>', h)
    h = re.sub(r"<script.*?</script>|<[^>]+>", "\n", h, flags=re.S)
    return re.sub(r"\s*\n\s*", "\n", h).strip() + "\n#DATA\n" + "\n".join(rows).replace("},{", "},\n{") + "\n#FIELDS\n" + "\n".join(typed)

def paged_parts(s, path):
    """Reads the paged report's ids, row batches, and totals through its JSON parts."""
    for _ in range(4):
        listed = s.json_get(path + "?part=ids"); ids = listed["ids"]
        rows = []
        changed = False
        for offset in range(0, len(ids), 500):
            group = ids[offset:offset + 500]
            result = s.json_get(path + "?part=rows&ids=" + "-".join(map(str, group)))
            if result.get("changed"):
                changed = True
                break
            rows.extend(result["rows"])
        if changed:
            continue
        totals = s.json_get(path + "?part=totals&last=" + str(listed.get("last", max((int(str(k).split("_")[0]) for k in ids), default=0))))
        id_sum = sum(int(x) for key in ids for x in str(key).split("_"))
        if totals.get("count") == len(ids) and totals.get("id_sum") == id_sum:
            return [
                "#REPORT IDS\n" + json.dumps(ids, ensure_ascii=False),
                "#REPORT ROWS\n" + json.dumps(rows, ensure_ascii=False, indent=2),
                "#REPORT TOTALS\n" + totals.get("html", ""),
            ]
    raise RuntimeError(f"Paged report changed repeatedly while reading {path}")

def take(name, day):
    """Reads the tables, every report, every delivery receipt and form, in Arabic and in English."""
    s = Shop("main"); s.set_clock(at(f"{date.fromisoformat(day) + timedelta(days=1)} 07:00:00")); out = {}
    for t in [r[0] for r in s.sql("SHOW TABLES")]:
        cols = [r[0] for r in s.sql(f"SHOW COLUMNS FROM {t}")]
        if "session" in t: continue
        out["table " + t] = [json.dumps(dict(zip(cols, r)), ensure_ascii=False) for r in s.sql(f"SELECT * FROM {t}")]; out["table " + t].sort()
    n = [r[0] for r in s.sql(f"SELECT receiving_id FROM ospos_receivings WHERE receiving_time<'{date.fromisoformat(day) + timedelta(days=1)}' ORDER BY 1")]; u = f"{day}/{day}"
    paths = [f"/reports/detailed_receivings/{u}/{k}/all/{m}" for k in ("all", "receiving", "returns") for m in ["all", *range(31, 39)]] + [f"/reports/summary_{k}/{u}/complete/all" + ("/0" if k == "discounts" else "") for k in ("sales", "categories", "items", "employees", "taxes", "sales_taxes", "suppliers", "discounts")]
    paths += [f"/reports/summary_expenses_categories/{u}/complete", f"/reports/summary_payments/{u}", f"/reports/detailed_sales/{u}/complete/all", "/reports/inventory_summary/all/all", "/reports/inventory_low", f"/sales/periodFigures?period=range&start_date={day}&end_date={day}", "/items/search?search=&limit=5000&offset=0&order=asc&sort=items.item_id", "/config"]
    paths += [f"/receivings/receipt/{i}" for i in n] + [f"/receivings/edit/{i}" for i in n] + [f"/reports/get_detailed_receivings_row/{i}" for i in n]
    paths += [f"/items/view/{r[0]}" for r in s.sql("SELECT DISTINCT item_id FROM ospos_receivings_items ORDER BY 1 LIMIT 60")]
    for user in ("admin", "owner"):
        S = Session(s, user).login()
        for p in paths:
            if user == "owner" and p == "/config": continue
            ajax = p.startswith(("/items/", "/sales/period", "/receivings/edit", "/reports/get_")); st, w, h = S.raw("GET", p, ajax=ajax); out[f"{user} {p}"] = [f"HTTP {st} {w}"] + clean(h).split("\n")
            if st == 200 and "report-loading-export" in h:  # a page that reads its rows afterwards; older versions have them in the page
                out[f"{user} {p}"].extend(paged_parts(S, p))
    json.dump(out, open(f"{HERE}/results/snap-{name}.json", "w", encoding="utf8"), ensure_ascii=False)
    print(name, "tables", sum(k.startswith("table") for k in out), "rows", sum(len(v) for k, v in out.items() if k.startswith("table")), "pages", sum(not k.startswith("table") for k in out), "not answered with 200:", [k for k, v in out.items() if v and v[0].startswith("HTTP") and not v[0].startswith("HTTP 200")][:10], "deliveries", len(n))

def diff(a, b):
    """Prints every changed line, the same change on many pages only once."""
    import difflib; from collections import defaultdict
    A, B = (json.load(open(f"{HERE}/results/snap-{x}.json", encoding="utf8")) for x in (a, b)); seen = defaultdict(list); same = order = 0
    for k in sorted(A.keys() | B.keys()):
        x, y = ([(l if k.startswith("table") else re.sub(r"0[67]:0\d:\d\d", "<now>", l)).rstrip(",") for l in z.get(k, [])] for z in (A, B))   # only the pages show the time of reading
        if x != y and sorted(l.strip("[],") for l in x) == sorted(l.strip("[],") for l in y): order += 1; continue
        if x == y: same += 1; continue
        if k.startswith("table"): d = ["-" + l for l in sorted(set(x) - set(y))] + ["+" + l for l in sorted(set(y) - set(x))]
        else: d = [l for l in difflib.unified_diff(x, y, lineterm="", n=0) if l[0] in "+-" and l[:3] not in ("+++", "---")]
        for l in d: seen[l].append(k)
    print("same:", same, "of", len(A.keys() | B.keys()), "| only another order:", order, "| different lines:", len(seen))
    groups = defaultdict(list)
    for l, ks in seen.items(): groups[tuple(ks) if len(ks) > 3 else ks[0]].append((l, ks))
    for g, v in groups.items():
        print(f"== {len(v[0][1])} page(s), e.g. {v[0][1][0]}: {len(v)} lines")
        for l, _ in v: print("  ", l)

if __name__ == "__main__": (take if sys.argv[1] == "take" else diff)(sys.argv[2], sys.argv[3])
