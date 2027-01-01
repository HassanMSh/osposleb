# Detailed Sales loads in groups, with a loading animation

- Issue: HassanMSh/osposleb#546
- Page: https://claude.ai/artifact/ESFS8Ru2aPiNodeYQ3QGTb
- Branch: `fix/big-reports`
- Made: 2027-01-01, from the real Detailed Sales page (`mislmani-dev` 2e1164e78) of a test shop with made-up sales. Arabic first, with switches for English, the four themes and phone size.
- Status: waiting for the owner.

## Decided
- 2027-01-01, owner, planner tab: "Yes and to introduce a loading icon animation instead of the user thinking it's hanging". Answer to: should the sales load in groups with a short pause between them, and the lines of a sale when its row is opened?

## Open
1. Should the totals at the bottom wait until all sales are loaded? Example: 4,500 of 9,000 sales are on screen, and the full month total would not match them. Recommended: wait.
2. What should a print with Ctrl+P show while loading? Example: a print at 4,500 of 9,000 sales is taken for the full month. Recommended: "Not complete: 4,500 of 9,000 sales" at the top of the paper.
3. Shop only, or also the restaurant? Example: a restaurant with 9,000 orders in a month gets the same error page today. Recommended: both, because they use the same page.

## Next step
After the owner's yes: build it. `loading.css` and `mock.js` show the states: starting, loading, failed, opening a sale, finished. The "not complete" line on paper is not in the mockup.
In Arabic the table cells run left to right, so the line "loading the items of this sale" needs its own `dir="rtl"`.
