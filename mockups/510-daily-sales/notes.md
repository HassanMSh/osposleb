# Daily Sales on the till

- Issue: HassanMSh/osposleb#510
- Page: https://claude.ai/artifact/YWx9MsenKEeFVFBUu3vS1a
- Made: 2026-12-31, from the real OSPOS page of a test shop with made-up sales. Arabic first, with switches for English and for light and dark.
- Status: waiting for the owner. The design is not approved.
- The other screen, Show sales in Reports, is in `../510-show-sales/`.

## Decided (owner)
- 2026-12-29: "daily sales are per user only".
- 2026-12-31, "Yes": every cashier opens their own Daily Sales without the reports permission, sees only their own sales of today, and cannot open old receipts.
- 2026-12-31, "Yes": the cashier sees their own totals.
- 2027-01-01, planner tab: "Why are mockups being mixed??", then "Yes for the mockup flow": one page per screen. This is not an approval of the design.
- 2027-01-01, asked "may a cashier print a copy of their own receipts of today?": "Yes they can". The copy is marked COPY with the time and logged (#390).
- 2027-01-01, on the line that explains the drawer total: "Go with your recommendation": a small line under the total, only when cash was paid out ("$88.25 cash - $8.00 expenses"). Nothing paid out, no line.
- 2027-01-01, planner tab, on a return given by another cashier: "Since the other cashier returned the money his drawer would be affected not the main cashier's right?" The cashier who gives the money back has it taken from their drawer, as the app counts it today.
- 2027-01-01, planner tab: "Even if the return was done multiple times on the same receipt untill it's completely returned right?" Yes: each part counts for the cashier who gave that part back.

- 2027-01-01, planner tab, asked "#510 (Daily Sales on the till): for the restaurant too? Each cashier then sees only their own sales.": "Yes". Shop and restaurant.

## Open
- Paging: proposed page numbers, 25 rows, in both screens; Show sales finds the 25 sales first. Measured times are in a comment on #510 (2027-01-01). Not decided.
- Approval of the Daily Sales design. Proposed in it, after the owner asked "Will it be paginated?": pages with the existing "lines per page" setting, newest first, totals and search over all of the cashier's sales of the day.
- Not in the design: starting a return from this page. Typing the receipt number in Return mode works.

## Changes
- 2026-12-31: first mockup, close to the old page. The owner asked: "check how the old till daily sales worked and suggest a better design for it".
- 2026-12-31: suggested design: short list, a sale opens to show its items and one button that prints a copy.
- 2027-01-01: the suggested design replaced the first mockup, and Show sales moved to its own page.
- 2027-01-01: the owner: "Could be better, more thoughtful on what would the cashier wants from the daily sales receipts". Redrawn: last receipt open and ready to print, items in every row, search by item or amount, receipt beside the list, returns linked to their receipt, card total. Cash given and change are left out, because the shop till does not save them (#463).
- 2027-01-01: the owner: "Not sure what I'm seeing it's confusing". Cut down to one list: two totals, search, tap a sale to open its receipt under it. Side panel, card total, drawer line and labels removed; the questions are folded away and asked one at a time.
- 2027-01-01: the owner likes the simple list, with one change: "just remove the short items summary from the row entry it's becomes useless once the items are too many and clutter and confuse the reader". Done: a row shows time, receipt number, payment and amount. The items are in the opened receipt.
