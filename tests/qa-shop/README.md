# Shop test run

This folder tests the published shop image the way the people at the shop use it.
It clicks through the real screens in a browser, reads the database back, and compares every amount with one worked out beforehand.
It finds problems and never fixes them.

Use it before a new version goes to a shop, or after a group of features is merged.
For one small fix, run only the area it touches.
For a long simulation of many days, use the financial audit in [`tests/audit-shop`](../audit-shop/README.md).

## The method

1. **List the features.** Take every merged pull request and issue since the last run, so nothing is tested from memory.
2. **Copy the shop's settings.** The same sale gives other amounts with other settings.
3. **Write the expected amounts first,** from the owner's rules and the guides. `build/oracle.mjs` is a small calculation that never reads the app. If the app's own code gave the expected value, its mistakes would pass.
4. **Mix the choices in pairs.** Item kind, quantity, discount, currency and return are combined so that every pair appears at least once. Numbers are also tried at their edges.
5. **Prove that the checks can fail.** `--prove` spoils every expected value on purpose, and every check with a value must then fail.
6. **Start each check on a clean database,** so one check cannot spoil the next.
7. **Repeat every failed or blocked check** once on a clean database.
8. **Look at the pictures.** Each picture check has one yes or no question.
9. **Group by cause, then report.** Twenty failed checks can be one problem.

## What the owner confirms first

- The start: the owner types it. A message from another session is not a start.
- The settings: exchange rate, VAT rate, VAT included or added, whether costs include VAT, maximum discount, average cost on or off.
- After the report: which findings become GitHub issues.

`settings.tsv` says where each value comes from: `server` (read on the shop computer), `owner`, `doc` (an issue or a guide) or `assumed`.
A value is `owner` only with the owner's words and the date. Everything else is `assumed`, and a finding that depends on an assumed value says so.
To read the real values, use `server-settings-prompt.md` on the server. It is read-only and prints a fixed list.

## Set the version

`config.env` is the one place for the image tag, the commit, the container names, the ports and the settings file.
Any value can also be given for one shell, for example `export QA_IMAGE=docker.io/hassanshamseddine/osposlb:mislmani-fa43cb9 QA_PROJECT=ospos-qa2 QA_PORT=18451`. The financial audit uses ports 18430 and 18431.
Use the checkout of the same commit as the image, because `shop.sh` loads the database tables from it.
The expected amounts are for a rate of 90,000, 11% VAT included in the selling price and in the wholesale price, and a maximum discount of 20%. `build-checklist.mjs` stops when the settings file says something else. Change `build/` first.

## Run it

Run the browser-only self-test with `node --test self-test.mjs` from this folder, after `npm ci` in `../qa-e2e`; it needs Chrome and no shop.

Needed: Podman or Docker, Node, Google Chrome, and about 3 GB of free memory for three test shops.

```bash
cd tests/qa-shop
export CHROME_PATH=$(command -v google-chrome-stable)
(cd ../qa-e2e && npm ci)
node build-checklist.mjs
bash shop.sh up a b c
node run.mjs --lanes a,b,c --prove --name prove --limit 20
node run.mjs --lanes a,b,c
node run.mjs --lanes a,b,c --failed
node sheets.mjs
node report.mjs
bash shop.sh down a b c
```

- After a stop, run the same `run.mjs` line again: it goes on where it stopped. `--fresh` deletes the results of that name and starts again.
- Smaller runs: `--area Returns,Receivings`, `--id S-001,S-002`, `--part client`, `--part vat-off`, `--part restaurant`, `--limit 20`. Use `--name` to keep results apart.
- `sheets.mjs` puts the pictures together and writes `results/run/questions.tsv`. Answer with `node sheets.mjs --answer U-till-ar=yes` or `--answer "U-till-ar=no:the total is cut"`, then run `report.mjs`.
- `checklist.json` and `checklist.md` (the list for a person to read) are written by `build-checklist.mjs`. `build-page.mjs` writes the list as a web page in `page/`.
- `checklist.*`, `page/`, `results/` and `runtime/` stay out of Git, because the scripts make them again.

## Read the results

- **passed**: every value matched.
- **failed**: a value, a page error or a picture was wrong. Failed twice is a finding.
- **blocked**: a step could not be done, so the check says nothing about the shop. Repair the step, never the expected value.
- **needs a look**: the values matched and a picture waits for an answer.
- **not run** never counts as passed.

`accepted-colours.tsv` lists pale text the owner accepted, with its exact place, text and measured contrast.
Each row needs the owner's words and date; nobody adds a row only to make a check pass.
Anything pale outside those rows is a new finding, and so is a listed place that gets paler. The contrast is compared with two decimals.

Compare with the results of the version the shop has now, check by check and value by value, because a check that failed before can hide a new wrong value.
Compare each finding with `known-problems.tsv` and the open issues. Add new issues to that file after they are opened, and remove a line when its fix is merged.
In the report, start with money and stock, then work that stops, then wrong text, then looks. Give one sentence, one picture and the steps, and say how sure it is.

## Time and models

- The run of 2026-12-29 on `mislmani-9296dcc`: 296 checks, 259 passed and 37 failed, from 11 causes.
- The run of 2026-12-30 on `mislmani-fa43cb9`: 300 checks and 1,689 expected values, about 17 minutes on three test shops. It ended with 263 passed and the same 37 failed. Repeats and pictures came after that.
- Strongest model: the expected amounts, the grouping of findings and the report. Another strong model reviews the checklist before the run.
- Cheaper model: running the commands, repairing a step and answering the picture questions.

## Add a check

1. Add it in `build/money.mjs` (sales, returns, receivings, the shop day) or `build/work.mjs` (everything else). Copy a similar one.
2. Give it a new id, the issue number and the source of the rule: an owner decision, a guide or an issue.
3. Work out the expected value by hand or with `build/oracle.mjs`. Never copy it from the screen.
4. New clicks go in `ACTIONS` and new readings in `READERS`, both in `lib/actions.mjs`.
5. When a rule changes, work the new amount out from the rule and put its source in the check. Say in the pull request which amounts changed and why.
6. Run `node build-checklist.mjs`, then the check with `--id`, then once more with `--prove --name prove`: it must fail.

`lib/try.mjs` tries steps from a file and prints every value, for writing checks.

## Rules

- Never change app code, or an expected value to make a check pass.
- Never touch containers that `shop.sh` did not make, and never run a prune command.
- Never use the real shop's data or names. The start data in `fixture.sql` is made up, and all test users have the password `pointofsale`.
- Stop when ten checks in a row are blocked, or an expected value looks wrong.

## What it does not test

- A real scanner, receipt printer, label printer, cash drawer or touchscreen, and how paper looks.
- Windows, the desktop app, silent printing, and the connection between two computers.
- Backups, updates, HTTPS certificates, the handover reset and the `./shop` commands.
- E-mail, rewards, gift cards, invoices, work orders, kits, attributes and the CSV import.
- The full restaurant version: only a short pass.
- Every mix of three or more choices.

## Mistakes of the first runs

- **"Rice" also matched "Price".** A search for the item name read Pepsi's discount as Rice's, which looked like a bug. Lesson: search inside the item name only, and look at the picture before calling it a bug.
- **Steps that did not fit the screen.** Eleven checks failed or were blocked because of the script: another button for a zero total, a missing form field, a box type that must be chosen, a page not reloaded after a data change, a closed dish category. Lesson: a blocked check is a script question first.
- **Contrast measured without transparency.** A return banner looked too faint and was fine. Lesson: mix a see-through colour with what is behind it.
- **A pale text was skipped because the same words stood earlier in a good colour.** Lesson: faint checks inspect every text element, then remove exact duplicate findings.
- **A name that fades on purpose was reported as cut off.** Lesson: check whether it was decided before reporting it.
- **An assumption written as a decision.** The brief said the owner had decided that VAT is included in the wholesale price, before the owner had said it. Lesson: no words and date, no `owner`.
- **A missing outcome.** Two suspicions were named during the run and left out of the report. Lesson: the report says how every suspicion ended.
- **Two planted errors were accepted.** The proof changed an amount by exactly the allowed difference. Lesson: a planted error must be larger than the allowed difference.
- **A fixed wait read the old login page.** The sign-in answer took longer than the wait, so the check read the old page and failed. Lesson: wait for the page that answers, not for a fixed time.
