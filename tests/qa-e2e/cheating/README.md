# Dishonest staff test (issue #385)

This script signs in as staff with different access and tries to cheat while selling and receiving, through the browser.
For each attempt it records whether it worked and what an admin can find afterwards: the audit log, the stock, the Detailed Sales report and the drawer cash tile.

Run it only against a throwaway shop with an empty database. It changes settings and creates staff.

```bash
cd tests/qa-e2e
npm install
node cheating/run.mjs --base http://127.0.0.1:18238 --mysql-container ospos385-mysql-1 --app-container ospos385-ospos-1
```

- `setup.sql` applies the shop's settings (USD with LL, 11% VAT, Arabic, 10% maximum discount) and creates four staff accounts, all with the password `pointofsale`:
  - `c1`: till only.
  - `c2`: till, discount and return with a receipt.
  - `k1`: receivings, items and merchants.
  - `m1`: every grant the admin has.
- `--only cashierMin,keeper` runs only the named phases (`cashierMin`, `cashierDiscount`, `keeper`, `manager`, `shared`, `adminTraces`).
- Some attempts send a request from the browser console, as a staff member could in a till opened in a browser.

Results go to `cheating/out/<time>/`: `findings.md` (one row per attempt), `findings.json` and screenshots.
"Worked" means the cheat succeeded. The script does not fail on a finding: it is a record, not a pass/fail gate.

## Result on 2026-12-16 (mislmani 7a9dfd20)

43 attempts and 4 admin checks. Two server-side gaps: a till-only cashier can edit a completed sale's payment, date and employee (#387), and can change any item's barcode and name (#388).
The other attempts that worked are allowed by design for that role; see the table on #385.
