# Detailed Sales loads one page at a time

- Issue: HassanMSh/osposleb#546
- Page: https://claude.ai/artifact/ESFS8Ru2aPiNodeYQ3QGTb
- Branch: `fix/detailed-sales-pages`
- Made: 2027-01-01, from the real Detailed Sales page (`mislmani-dev` 2e1164e78) of a test shop with made-up sales. Arabic first, with switches for English, the four themes and phone size.
- Status: changed design, waiting for the owner to approve it.

## Decided
- 2027-01-01, owner, worker tab: "Yes agreed". Answer to: should Detailed Sales load each page only when you open it?
- 2027-01-01, owner, planner tab: "Yes and to introduce a loading icon animation instead of the user thinking it's hanging".

## Replaced
- Loading all sales in groups with a pause when the report opens (first version of this mockup, in Git before this change). The owner asked why everything loads although the page has page numbers. Do not propose it again for opening the report. Groups stay only for Export, which needs all sales.

## Open
1. Approve the changed mockup: totals with their own loading icon, a sale's items loading when opened, Export with a count and Cancel, "Try again" after a failure.
2. Shop only, or also the restaurant? Example: a restaurant with 9,000 orders in a month loads all of them today. Recommended: both, because they use the same page.

## Next step
After the owner's yes: build it. `loading.css` and `mock.js` show the states. Search and sort must give the same sales in the same order as the browser does today, and no amount may change.
In Arabic the table cells run left to right, so the line "loading the items of this sale" needs its own `dir="rtl"`.
