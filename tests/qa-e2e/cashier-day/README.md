# Cashier and stock keeper day (issue #369)

This script acts out one shop day through the browser and then checks that the numbers agree.
It creates merchants and items with offers and dates, records deliveries and a merchant return, makes sales with discounts, offers, a held sale, a linked return and a reprint, and finally reads the reports, the stock and the receiving audit lines.
A short second pass switches the till to the restaurant version and records one delivery and opens the shared reports.

Run it only against a throwaway shop with an empty database. It changes settings and creates employees.

```bash
cd tests/qa-e2e
npm install
node cashier-day/run.mjs --base http://127.0.0.1:18234 --mysql-container ospos369-mysql-1 --app-container ospos369-ospos-1
```

- `--base` is the address of the throwaway shop.
- `--mysql-container` is used for the setup (settings and the two cashiers) and to read saved values afterwards. Every sale, delivery, item and merchant is made through the browser.
- `--app-container` is used only to clear the settings cache after the setup.
- Set `CHROME_PATH` when Chrome is not at `/usr/bin/google-chrome`.

The expected numbers are written by hand in `expected.mjs`, before the run, from the shop rules in `docs/` (prices kept in dollars with two decimals, LL rounded to 1,000 per unit, VAT 11% added on top and rounded once per sale).
Results go to `cashier-day/out/<time>/`: `results.json`, `summary.md` with one row per check, and screenshots of every step.
The run must start and end on the same day in Beirut time, because the reports are read for today.

## Result on 2026-12-15 (mislmani d365566d5)

215 checks passed and 1 failed: the Payments report splits cash into `Cash` and `نقدي` (#371). The script exits with code 1 while any check fails.

## Result on 2026-12-16 (fix/cash-type-change-vat, #371 #374 #373)

222 checks passed and none failed. The new checks show cash as one line in Daily Sales and the Payments report, as the English and the Arabic cashier, and the change helper's pound change rounded to 1,000 LL (S1 79,000, S4 44,000, S5 232,000 LL). The setup names the tax `VAT`.
The whole-sale LL discount sale (S6) charges $15.84 (the $0.56 discount taken from the $16.40 total). A first hand rule that rounded each line share gave $15.83; the expected value follows the app and the shop guide.

## Result on 2026-12-16 (#382)

223 checks passed and none failed. S5 now enters a 10% rice line discount, S6 enters a 10% whole-sale discount, and the browser check confirms the LL discount selectors are gone. S6 starts at $14.92 before the whole-sale discount; 10% is $1.492, rounded to $1.49, leaving $13.43 before TVA. The detergent line carries $1.33 TVA after its 10% discount, so the sale total is $14.76. The LL line totals are 1,332,000 + 135,000 = 1,467,000 LL; the 10% discount rounds to 147,000 LL, leaving 1,320,000 LL.

## Result on 2026-12-21 (fix/cash-one-value, #425 #422)

229 checks passed and none failed. The new `saleedit.mjs` step checks that no payment saved today uses an Arabic word, then has the English admin change only the comment of S2 (an Arabic cashier's sale) twice: as saved (`Cash`) and after setting its payment to `نقدي` like a sale saved before this fix. Both times the payment row stays as it was and the audit edit line has no payment change.
