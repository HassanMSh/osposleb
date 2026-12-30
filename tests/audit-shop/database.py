"""Copies the whole database, sessions too, and shows what a command changed in it.
Usage: python3 database.py take NAME | diff NAME NAME     writes results/db-NAME.json"""
import json, os, subprocess, sys
from collections import defaultdict
from lib import CONF, HERE
DB = os.environ.get("AUDIT_DB", CONF["PROJECT"] + "-main-db")
def sql(q):
    """Rows of a query, straight from the database container."""
    r = subprocess.run(["docker", "exec", "-i", DB, "sh", "-c", 'mariadb --default-character-set=utf8mb4 -uroot -p"$MYSQL_ROOT_PASSWORD" ospos -N -B'], input=q.encode(), capture_output=True)
    if r.returncode: raise RuntimeError(r.stderr.decode()[-400:])
    return [l.split("\t") for l in r.stdout.decode("utf8", "replace").split("\n") if l]
def take(name):
    """Saves every row of every table, sessions too."""
    names = [t for t, in sql("SHOW TABLES")]; out = {}; now = None
    for r in sql("".join(f"SELECT '#TABLE','{t}'; SHOW CREATE TABLE {t}; SELECT '#ROWS',''; SELECT * FROM {t};" for t in names)):
        if r[0] == "#TABLE": now = out[r[1]] = [[], []]; part = 0
        elif r[0] == "#ROWS": part = 1
        else: now[part].append("\t".join(r))
    for v in out.values(): v[0].sort(); v[1].sort()
    if len(out) != len(names) or not all(v[0] for v in out.values()): sys.exit("the copy is not complete")
    json.dump(out, open(f"{HERE}/results/db-{name}.json", "w"), ensure_ascii=False); print(name, len(out), "tables", sum(len(v[1]) for v in out.values()), "rows")
def diff(a, b):
    """Prints which tables and which columns changed."""
    A, B = (json.load(open(f"{HERE}/results/db-{x}.json")) for x in (a, b)); n = 0
    for t in sorted(A.keys() | B.keys()):
        x, y = A.get(t, [[], []]), B.get(t, [[], []])
        if x == y: continue
        n += 1; gone, new = sorted(set(x[1]) - set(y[1])), sorted(set(y[1]) - set(x[1])); cols = defaultdict(int); names = [c for c, *_ in sql(f"SHOW COLUMNS FROM {t}")]
        if len(gone) == len(new):
            for g, w in zip(gone, new):
                for c, i, k in zip(names, g.split("\t"), w.split("\t")): cols[c] += i != k
        print(f"  {t}: {len(gone)} rows gone, {len(new)} new" + (", table definition changed" if x[0] != y[0] else "") + (f", columns {({c: v for c, v in cols.items() if v})}" if cols else ""))
    print(a, "->", b, "NOTHING changed" if not n else f"{n} tables changed")
if __name__ == "__main__": (take if sys.argv[1] == "take" else diff)(*sys.argv[2:])
