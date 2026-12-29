# Shop audit: one simulated month against separate books

An accountant's check of the shop version. It runs a month of sales, deliveries and expenses through the app, keeps its own books, and compares them with every report.

Use it before a release that touches prices, VAT, discounts, returns, receivings, costs or reports, and as the check for fixes of money bugs. For a check of single features, use the QA checklist instead.

## What the owner must confirm first

- The VAT rate, tax included or not, the exchange rate, and the version to audit.
- Whether wholesale prices are typed with VAT in them. Answered on 2026-12-29, quoted in rule R12 of `ledger.py`.
- Every value marked `assumed` in `settings.tsv` that a finding depends on.
- What to do where a rule is not written down. `ledger.py` says which rules those are.

A setting is "from the owner" only with a quote and a date. Everything else is `assumed`, and a finding that depends on an assumption must say so.

## One place to change for another version

- `shop.conf`: the image with its full tag, the project name, the ports and the settings file. `IMAGE` is empty on purpose. `AUDIT_IMAGE`, `AUDIT_PROJECT`, `AUDIT_PORT`, `AUDIT_CLEAN_PORT` and `AUDIT_SETTINGS` win over the file.
- `settings.tsv`: every shop setting, with the source of each value.
- The database is built from the `app/Database` files of the checkout, so check out the commit of the image.
- Never use a real shop, another session's containers, or port 18200.

## Run it

You need `docker` (or Podman under that name), Python 3.12 or newer, `curl` and `jq`. Run everything in this folder.

```console
export AUDIT_IMAGE=docker.io/hassanshamseddine/osposlb:<branch>-<sha>
bash fetch.sh
python3 plan.py
bash shop.sh up main
python3 -c "from lib import *; Session(Shop(), 'admin').login()"
python3 setup.py
python3 run.py import
python3 compare1.py --import
python3 run.py boxes
python3 run.py days 1 1
python3 compare1.py
python3 causes.py
python3 compare2.py
```

1. `fetch.sh` is optional. It downloads product names once from Open Food Facts. That data has its own licence (ODbL), so it is not in this repository. Without it, `plan.py` uses made-up names.
2. `plan.py` makes the items and the month from one seed. The same names give the same month, and different names give another month.
3. The admin must sign in once before `setup.py`, because the first sign-in prepares the database. The other accounts are `owner`, `keeper` and `cashier1` to `cashier4`, with the same test password as the admin (in `lib.py`).
4. Stop after day 1. Compare, and correct the audit's own tools until every difference has a cause.
5. Then run `python3 run.py days 2 30` and the last three comparisons again.
6. Repeat each suspected app error on a clean shop: `bash shop.sh up clean`, the admin sign-in with `Shop('clean')`, `python3 setup.py clean`, `python3 run.py import clean`, `python3 proof.py`, `python3 race.py`.
7. Last, run `python3 tamper.py`. It copies the month to the clean shop, changes 8 small amounts and must report all 8. The clean shop then holds wrong figures on purpose.

`bash shop.sh down main` and `bash shop.sh down clean` remove the shops with their data.

A stopped run continues when you start it again. `data/journal-main.jsonl` lists what the shop really did, and an event without an answer is never counted. Refused requests are in `results/refused-main.txt`.

Everything in `data/`, `results/` and `runtime/` is made by the scripts and stays out of Git.

## How it works, and why

- **The app does the work.** Sales, returns, deliveries, expenses, boxes and new prices go through the same requests a browser sends, by a signed-in user. SQL only sets up the empty shop and reads results.
- **A clock that can be set.** `clock.c` changes the time inside the web container only, so each sale carries its simulated day and hour. The database keeps the real time. The app's own dates come from PHP, so the reports are right.
- **Books that do not copy the app.** `ledger.py` works in whole cents and whole pounds from the plan and the journal. Each rule names its source.
- **Three levels.** `compare1.py` compares each sale, delivery, expense and item. `compare2.py` compares the day, the week and the month in the reports.
- **Causes, not lists.** `causes.py` works out each known cause again on its own and counts what it explains. Anything unexplained is a new finding or an audit mistake.

## How each report is compared

- Summary reports (sales, categories, items, employees, VAT, sales VAT, merchants, discounts): totals, rows added up, and for all, sales only and returns only. Sales and categories also per week.
- Detailed sales: every sale, all amounts.
- One employee: VAT, total and cost per cashier.
- Receivings: all, deliveries only and returns only, per period and per merchant.
- Expenses and payments: per period.
- Show sales, with cost, profit and drawer: month, every week and every day.
- Inventory: value and pieces, in total and per item.
- The reports against each other, and a sample of old receipts opened again.

## Time and models

- Measured on 2026-12-29 on a laptop shared with other test shops: import 20 to 25 seconds, boxes about 2 minutes, one simulated day 70 to 115 seconds, the whole month about 40 minutes, `compare2.py` 75 seconds.
- Use the strongest model for the rules in `ledger.py` and for judging differences. Have a second, different model review the rules before the month, and ask it only for wrong rules.
- Running the scripts again needs only a cheap model.

## Add a check

- A new kind of event: add it in `make_month` in `plan.py`, do it in `run.py`, book it in `ledger.py`.
- A new report figure: add a `put(...)` line in `compare2.py`.
- A new rule: add it to the list at the top of `ledger.py` with its source, and an example to `selftest`.
- Plant an error for it in `tamper.py` and see that it is found.

## What to change after these fixes

The audit is the check for them. On the version that has the fix:

- **#521** (VAT 1 cent too high): no change. `vat_cut` in `causes.py` must be 0.
- **#523** (wholesale prices include VAT): change three things.
  - In `plan.py`, a delivery's typed price must have VAT in it: remove `100 / 111`.
  - In `ledger.py`, rule R9 takes the VAT out of the typed price instead of adding it.
  - In `compare2.py`, the expected profit before VAT takes the VAT out of the cost.
  - Proof 3 in `proof.py` must then pay the wholesale price and no more.
- **#524** (merchants report): no change. The merchants rows must add up to the total. After the import, `supplier` must match. Then remove the line in `run.py` that sets the merchant because the import drops it.
- **#525** (cost of a return): no change, rule R8 already expects it. `return_cost` must be 0.
- **#526** (error page): no change. `race.py` must find 0 error pages and `results/refused-main.txt` must not exist.

## What it does not test

- Printers, scanners, the drawer, the screens themselves, and the restaurant version.
- Cash in dollars and in pounds, because the app does not save which one the customer paid with.
- Returning an offer with its receipt, invoices, customers, graphs, and a new exchange rate during the month.
- The time the database writes by itself, because its clock is not changed.

## Mistakes of the first audit, and the lesson

- An assumption was reported as a fact: that wholesale prices have VAT in them. It turned out to be right, but the owner had not said it. Mark assumptions and say which findings depend on them.
- Totals were read before the month was complete, because the run had stopped on day 26. Look at the end of the run's log first.
- The idle limit was set to 600 minutes. The app takes at most 480 and silently used 10, so users were signed out. Read a setting back.
- Parallel report readers used one account and signed each other out. An account can be signed in only once.
- The second reader saw Arabic labels, so the totals were not found. A missing figure must stop the script, not be skipped.
- The books first valued deliveries typed in LL from prices kept in cents, the way the app does (#260). The second model found it. Write a rule from its source, not from the app.
- A made-up barcode matched a real one, and the whole import was refused. Made-up barcodes now have their own range.
- The order of the downloaded files changed the plan. The order is now fixed, so the same seed gives the same month.
- A comparison looks right when it finds nothing. Run `tamper.py`.
