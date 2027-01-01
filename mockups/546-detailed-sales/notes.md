# Detailed Sales loads one page at a time

- Issue: HassanMSh/osposleb#546
- Page: https://claude.ai/artifact/ESFS8Ru2aPiNodeYQ3QGTb
- Branch: `fix/detailed-sales-pages`
- Made: 2027-01-01, from the real Detailed Sales page (`mislmani-dev` 2e1164e78) of a test shop with made-up sales. Arabic first, with switches for English, the four themes and phone size.
- Status: approved and built on 2027-01-01, pull request https://github.com/HassanMSh/osposleb/pull/647.

## Decided
- 2027-01-01, owner, worker tab: "Yes". Answer to: do you approve this mockup, for both the shop and the restaurant?
- 2027-01-01, owner, worker tab: "Yes agreed". Answer to: should Detailed Sales load each page only when you open it?
- 2027-01-01, owner, planner tab: "Yes and to introduce a loading icon animation instead of the user thinking it's hanging".

## Replaced
- Loading all sales in groups with a pause when the report opens (first version of this mockup, in Git before this change). The owner asked why everything loads although the page has page numbers. Do not propose it again for opening the report. Groups stay only for Export, which needs all sales.

## Open
Nothing.

## Next step
Build it. `loading.css` and `mock.js` show the states. Search and sort must give the same sales in the same order as the browser does today, and no amount may change.
In Arabic the table cells run left to right, so the line "loading the items of this sale" needs its own `dir="rtl"`.
