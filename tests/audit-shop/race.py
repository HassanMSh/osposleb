"""How often does a page fail when the settings cache expires while several tills ask at once? Runs on the clean shop for about 40 seconds."""
import time
from concurrent.futures import ThreadPoolExecutor
from datetime import timedelta
from lib import Refused, Session, Shop, at
s = Shop("clean"); now = at("2026-11-03 08:00:00"); s.set_clock(now); C = [Session(s, u) for u in ("cashier1", "cashier2", "cashier3", "cashier4")]; [c.login() for c in C]; bad = n = 0; end = time.time() + 40
def ask(c):
    """1 when the page fails with an error 500."""
    try: c.get("/sales"); return 0
    except Refused as x: return 1 if "HTTP 500" in str(x) else 0
with ThreadPoolExecutor(4) as p:
    while time.time() < end: now += timedelta(seconds=62); s.set_clock(now); n += 1; bad += sum(p.map(ask, C))
print(n, "expiries with 4 tills asking at once:", bad, "error pages")
