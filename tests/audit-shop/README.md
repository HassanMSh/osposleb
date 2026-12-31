# Shop audit: one simulated month against separate books

An accountant's check of the shop version. It runs a month of sales, deliveries and expenses through the app, keeps its own books, and compares them with every report.

Use it before a release that touches prices, VAT, discounts, returns, receivings, costs or reports, and as the check for fixes of money bugs. For a check of single features, use the QA checklist instead.

## Which part to run

| When | Run | Time |
|---|---|---|
| A change of prices, VAT, discounts, costs or reports | "Run it", days 1 to 3 | about 10 minutes |
| A release with many money changes | "Run it", the whole month | about 50 minutes |
| Before a client's server is updated | "Test an update" | about 10 minutes |
| A change of the restaurant version, item import or merchants report | "Short checks" | about 1 minute |
| A command that repairs data | `database.py` before and after it | seconds |

## What the owner must confirm first

- The VAT rate, tax included or not, the exchange rate, and the version to audit.
- Whether wholesale prices are typed with VAT in them. Answered on 2026-12-29, quoted in rule R12 of `ledger.py`.
- Every value marked `assumed` in `settings.tsv` that a finding depends on.
- What to do where a rule is not written down. `ledger.py` says which rules those are.

A setting is "from the owner" only with a quote and a date. Everything else is `assumed`, and a finding that depends on an assumption must say so.

## One place to change for another version

- `shop.conf`: the image with its full tag, the project name, the ports and the settings file. `IMAGE` is empty on purpose. `AUDIT_IMAGE`, `AUDIT_PROJECT`, `AUDIT_PORT`, `AUDIT_CLEAN_PORT` and `AUDIT_SETTINGS` win over the file.
- `settings.tsv`: every shop setting, with the source of each value.
- `VAT_IN_FROM` in `shop.conf`: the first day with "Wholesale prices include VAT" ticked. The month starts with the setting off and one day of deliveries without sales, so old and new deliveries are both in it.
- `CORRECTED=1` in `shop.conf`: only after `./shop correct-delivery-vat --apply`. The books then expect the new rule on every delivery, except for the barcodes in `EXEMPT_LATER`.
- The database is built from the `app/Database` files of the checkout, so check out the commit of the image.
- Never use a real shop, another session's containers, or port 18200.

## Run it

You need `docker` (or Podman under that name), Python 3.12 or newer, `curl` and `jq`. Run everything in this folder.

```console
export AUDIT_IMAGE=docker.io/hassanshamseddine/osposlb:mislmani-fa43cb9   # put the tag to audit here
bash fetch.sh
python3 plan.py
bash shop.sh up main
python3 -c "from lib import *; Session(Shop(), 'admin').login()"
python3 setup.py
python3 run.py import
python3 compare1.py --import
python3 run.py boxes
python3 run.py days 1 1
python3 setting.py
python3 run.py days 2 2
python3 compare1.py
python3 causes.py
python3 compare2.py
```

1. `fetch.sh` is optional. It downloads product names once from Open Food Facts. That data has its own licence (ODbL), so it is not in this repository. Without it, `plan.py` uses made-up names.
2. `plan.py` makes the items and the month from one seed. The same names give the same month, and different names give another month.
3. The admin must sign in once before `setup.py`, because the first sign-in prepares the database. The other accounts are `owner`, `keeper` and `cashier1` to `cashier4`, with the same test password as the admin (in `lib.py`).
4. `setting.py` ticks "Wholesale prices include VAT" on the Settings page after day 1, and reads the saved value back.
5. Stop after day 2. Day 1 has no sales, so `compare2.py` needs day 2. Compare, and correct the audit's own tools until every difference has a cause.
6. Then run `python3 run.py days 3 30` and the last three comparisons again.
7. Repeat each suspected app error on a clean shop: `bash shop.sh up clean`, the admin sign-in with `Shop('clean')`, `python3 setup.py clean`, `python3 run.py import clean`, `python3 setting.py clean`, `python3 proof.py`, `python3 race.py`.
8. Last, run `python3 tamper.py`. It copies the month to the clean shop, changes 8 small amounts and must report all 8. The clean shop then holds wrong figures on purpose.

`python3 tills.py <issue project>` answers another question: can tills that finish at the same moment stop each other?
It runs on a throwaway shop of `tools/ospos-test.sh`, never on the audit shop, and must report 0 refused sales, 0 database deadlocks and 0 wrong sums.
Add `--deliveries` to receive the same items at the same time.
`bash shop.sh down main` and `bash shop.sh down clean` remove the shops with their data.

A stopped run continues when you start it again. `data/journal-main.jsonl` lists what the shop really did, and an event without an answer is never counted. Refused requests are in `results/refused-main.txt`.

Everything in `data/`, `results/` and `runtime/` is made by the scripts and stays out of Git.

## Test an update

This shows that an update changes nothing by itself, and that the next day is right. Do "Run it" up to and with `run.py days 1 1`, with `AUDIT_IMAGE` set to the version the client has now, and put the new image with its full tag in `NEW_IMAGE`. Then:

```console
python3 snapshot.py take old 2026-11-01
bash swap.sh "$NEW_IMAGE"
python3 snapshot.py take new 2026-11-01
python3 snapshot.py diff old new
python3 setting.py
python3 run.py days 2 3
python3 compare1.py
python3 compare2.py
```

- `snapshot.py` saves every table except the sessions, and about 250 pages: reports, receipts, delivery forms, item forms and settings, for two users. `diff` prints each changed line in full, so send its output to a file. Every line must have a reason in the pull requests between the two versions.
- `swap.sh` starts the new image on the same data, so the migrations run as they do on a client.
- Versions before #538 do not save the merchants of the import. `compare1.py --import` then reports `supplier` for every item, which is expected on the old version only.
- This does not run `./shop update` or its backup. Test those with the real command on a separate installation.

## Short checks

Each prints PASS or FAIL and stops with an error when something is wrong. They work on the main shop and add sales and deliveries that are not in the books, so run them last, after `run.py boxes`, and on a day without other sales.

- `python3 hundred.py`: one delivery of 100 different items is saved whole (#541).
- `python3 merchants.py 2026-12-06`: the item import saves merchants and refuses unknown ones, and the merchants report adds up (#524).
- `python3 restaurant.py 2026-12-05`: a short day on the restaurant version, with add-ons, a discount, a held sale, a return, a kitchen ticket, a delivery and the reports. It sets the shop layout back at the end.
- `python3 database.py take before`, then the command to check, then `take after` and `diff before after`: which tables and columns the command changed, and in how many rows.

## How it works, and why

- **The app does the work.** Sales, returns, deliveries, expenses, boxes and new prices go through the same requests a browser sends, by a signed-in user. SQL only sets up the empty shop and reads results.
- **A clock that can be set.** `clock.c` changes the time inside the web container only, so each sale carries its simulated day and hour. The database keeps the real time. The app's own dates come from PHP, so the reports are right.
- **Books that do not copy the app.** `ledger.py` works in whole cents and whole pounds from the plan and the journal. Each rule names its source.
- **Expected values never come from the app.** They follow from what was typed (the plan), what was accepted (the journal) and the rules in `ledger.py`. Do not copy a total from the app or from the command under test into a check: work it out from the typed prices. The short checks have their amounts worked out by hand, with the sum next to them.
- **Three levels.** `compare1.py` compares each sale, delivery, expense and item. `compare2.py` compares the day, the week and the month in the reports.
- **Causes, not lists.** `causes.py` works out each known cause again on its own and counts what it explains. Anything unexplained is a new finding or an audit mistake.

## How each report is compared

- Summary reports (sales, categories, items, employees, VAT, sales VAT, merchants, discounts): totals, rows added up, and for all, sales only and returns only. Sales and categories also per week.
- Detailed sales: every sale, all amounts.
- One employee: VAT, total and cost per cashier.
- Receivings: all, deliveries only and returns only, per period and per merchant.
- Expenses and payments: per period.
- Old receipts opened again: a shop value of 0 means that the exact amount is not on the receipt. Look at the receipt before calling it an error, because an LL total rounded another way gives the same line.
- Show sales, with cost, profit and drawer: month, every week and every day.
- Inventory: value and pieces, in total and per item.
- The reports against each other.

## Time and models

- Measured on 2026-12-30 on a laptop with other test shops running: import 20 seconds, boxes about 95 seconds, a day with sales 85 to 115 seconds, the whole month about 40 minutes, `snapshot.py` 40 seconds each time, `compare2.py` 16 seconds for two days and 75 seconds for a month, `tamper.py` 30 seconds, the short checks about 25 seconds together.
- Use the strongest model for the rules in `ledger.py` and for judging differences. Have a second, different model review the rules before the month, and ask it only for wrong rules.
- Running the scripts again needs only a cheap model.

## Add a check

- A new kind of event: add it in `make_month` in `plan.py`, do it in `run.py`, book it in `ledger.py`.
- A new report figure: add a `put(...)` line in `compare2.py`.
- A new rule: add it to the list at the top of `ledger.py` with its source, and an example to `selftest`.
- Plant an error for it in `tamper.py` and see that it is found. Undo planted errors in a shop that is still needed, and prove it with `database.py`.

## Known bugs, and what the audit shows

- **#521** (VAT 1 cent too high): open. `vat_cut` in `causes.py` explains each case. It must be 0 after the fix.
- **#523** (wholesale prices include VAT): fixed. Rules R9 and R12 in `ledger.py` expect it, and proof 3 in `proof.py` must pay the wholesale price and no more.
- **#524** (merchants report and import): fixed. The merchants rows must add up to the total.
- **#525** (cost of a return): rule R8 already expects the fix. `return_cost` must be 0 after it.
- **#526** (error page when the settings expire): fixed. `race.py` must find 0 error pages.
- **#260** (LL deliveries kept in cents): open. `compare1.py` counts the delivery differences it explains. A typed LL price equal to the shown one keeps the saved cents, and those few lines must be explained by hand.
- **#541** (long deliveries lost): fixed. `hundred.py` must pass.
- Reports > Detailed Sales fails above about 4,900 sales in one period, so `compare2.py` can stop on a full month.

## What it does not test

- Printers, scanners, the drawer and the screens themselves. Pages are read and sent by script, not clicked in a browser.
- VAT rates other than 11% and no VAT. The month has only these two.
- The restaurant version, except for the short day in `restaurant.py`.
- `./shop update`, its backup, Windows, and several PCs over HTTPS.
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
- An expected total was copied from the first run of the command under test, so the check could never fail. Work it out from the typed prices.
- Two runs at once shared one folder and spoiled each other. Give each run its own checkout, project name and ports.
