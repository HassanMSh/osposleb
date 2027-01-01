# Shut down the shop button

- Issue: HassanMSh/osposleb#508, part 1
- Page: https://claude.ai/artifact/8BMfwpFZnv1Tj2CDfsUv1E
- Branch: `feat/shop-shutdown-updates`
- Made: 2026-12-31, from the real OSPOS pages of a test shop with made-up names. Arabic first, with a switch for English. The top bar is shown in all four colour themes.
- Status: approved 2027-01-01 (button, flow and warnings) and built: PRs #606, #615 and #625. Not tested on a shop PC yet. The update part moved to `mockups/508-updates/`.

## Decided (owner, 2026-12-31)
- "Don't catch windows shutdown just add a shutdown shop button."
- "Yes we should use SemVer" (clients get only numbered releases that the owner approves).
- "For now only admin (me), later we can allow the client's own account as well once it's stable and safe enough."
- App installer public on GitHub and unsigned: "Yes that's fine if you think that's the simplest/cheapest option."
- The first version, with the button as a plain link beside Sign out, was refused: "No the client might mistake it for sign out it should be clearer with a read rounded box." ("read" is taken as red.)
- Windows test PC (question 9): "No windows tests untill I say so".
- 2027-01-01, on the changed page: "The shutdown button and the shutdown flow and warnings but the update flow and the UI is not". Read as: the shutdown part is approved, the update part and its screens are not.
- 2027-01-01, in the planner tab: may GitHub's own Windows machine test the two Windows tasks? "Yes". This is not a test on a shop PC; "No windows tests untill I say so" still holds for those.

## Changed after that answer
- "Shut down the shop" is a red button in a rounded box with the power icon, beside the clock, on the other side of the top bar from Sign out. Red #c62828 with white text: contrast 5.6 in all four themes.
- The page says what stays unproven without the Windows test, what can be checked on the laptop, and that the buttons stay hidden at clients until the test.

## Open
1. Should `./shop stop` later stop the same clean way? Recommended: yes, after the Windows test. The shop then comes back at the next PC start.

## Next step
Step 1, `./shop close` (PR #606), and step 2, the two Windows tasks (PR #615), are merged. Step 3 is the button and its messages (PR #625).
Differences from the mockup: the warning text is dark on orange because white was hard to read, and the app also has pages for "closing", "not closed", "did not close cleanly" and "did not start".
