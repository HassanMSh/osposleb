# Operator documentation

This directory holds the documentation an operator needs to install, run, and maintain this OSPOS fork. It is tracked in Git.

Upstream OSPOS once generated API documentation into `docs/` and therefore ignored the whole directory in `.gitignore`. That generator is no longer part of the project, so the ignore rule was removed and this directory is now used for fork documentation only.

Upstream files outside this directory are left as the original developers wrote them. Do not move upstream documentation such as `README.md`, `INSTALL.md`, `BUILD.md`, `UPGRADE.md`, `CHANGELOG.md`, `SECURITY.md`, or `CODE_OF_CONDUCT.md` into this directory.

## Layout

- `backup-and-restore.md` — hourly, daily, weekly, monthly and manual backup retention, and restore steps for Windows and Linux.
- `operations-runbook.md` — startup, checks, updates, support logs, and install tasks.
- [performance-limits.md](performance-limits.md) — how many items, sales, deliveries and registers the app can handle, and which computer to choose.
- `test-plan.md` — critical workflow checks and recorded hardening proofs.
- `qa-scenarios.md` — cashier item and sale scenarios, and how to run the browser QA suite in `tests/qa-e2e/`.
- [kitchen-stock.md](kitchen-stock.md) — how to record ingredient purchases, kitchen use, and month-end stock totals.
- [shop-receivings.md](shop-receivings.md) — how the shop records supplier deliveries, price changes, and returns, and reads month-end spending and profit.
- [shop-expenses.md](shop-expenses.md) — who can record expenses, how to add one, and where to read the monthly total.
- [shop-item-dates-and-quick-categories.md](shop-item-dates-and-quick-categories.md) — how to record item dates and choose items for the shop till's Categories window.
- [shop-discounts.md](shop-discounts.md) — how to apply a per-item or whole-sale discount on the shop till, and how rollback affects saved discounts.
- [item-offers.md](item-offers.md) — how to create, sell, discount, return, remove, and print labels for item offers on the shop till.
- [item-barcodes.md](item-barcodes.md) — how to add and move extra item barcodes on the shop till.
- [till-permissions.md](till-permissions.md) — what the return and discount permissions allow, and how existing and new staff are assigned them.
- [returns.md](returns.md) — how to return receipt items, what the till refuses, and when a no-receipt return is allowed.
- `windows-client-install.md` — step-by-step checklist for a new Windows shop computer, the one-time switch to `./shop` for a shop installed by hand, and the Chrome shortcuts for silent receipt printing, with the problems found on the first run.
- [multi-register-setup.md](multi-register-setup.md) — set up one server PC with several registers and an office PC, over HTTPS on the shop network.
- [desktop-app.md](desktop-app.md) — install and test the OSPOS Till app (Windows, and a Linux version) with receipt and barcode label printers.

Later phases may add hardware setup notes to this directory.

## Internal records

Decision records, the implementation plan, the progress checklist, the gap analysis, and the working audits live in `docs/adr/`. That directory is deliberately untracked and never committed. It is written for whoever implements the fork, not for the operator running the shop, so it is kept on the developer's machine only.

## Conventions

- Document only what helps installation, operation, testing, backup, restoration, hardware setup, or future maintenance.
- Never record secrets, credentials, customer data, or database contents here.
- Do not soft-wrap lines. Keep each sentence or bullet on one line, except inside fenced code blocks.
