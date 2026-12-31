# Daily Sales on the till, separate from Show sales in Reports

- Issue: HassanMSh/osposleb#510
- Page: https://claude.ai/artifact/YWx9MsenKEeFVFBUu3vS1a
- Made: 2026-12-31, from the real OSPOS pages of a test shop with made-up sales. Arabic first, with switches for English, light and dark.
- Status: waiting for the owner.

## Decided before the mockup (owner)
- 2026-12-29: "daily sales are per user only", and Show sales "should be filtered per user not per sale type".
- 2026-12-31, "Yes": every cashier opens their own Daily Sales without the reports permission and sees their own totals.

## Open
Seven questions stand under the mockup, each with a recommendation.

## Changes
- 2026-12-31: the drawer line of question 2 ($88.25 cash in - $0.00 merchants - $8.00 expenses) is in Daily Sales, marked as a proposal. Not decided.

- 2026-12-31: owner, in the worker tab: "The cashier can't print a selected receipt from the daily" and "check how the old till daily sales worked and suggest a better design for it". Added a suggested Daily Sales (`suggest-*.html`, `suggest.js`) next to the first mockup: short list, a sale opens to show its items and one button that prints a copy. The first sentence can mean "this is missing" or "this is not allowed": asked the owner, not decided.
