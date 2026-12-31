# Shut down the shop button, and updates by approved releases

- Issue: HassanMSh/osposleb#508, parts 1 and 3 (with #318)
- Page: https://claude.ai/artifact/8BMfwpFZnv1Tj2CDfsUv1E
- Branch: `feat/shop-shutdown-updates`
- Made: 2026-12-31, from the real OSPOS pages of a test shop with made-up names and versions. Arabic first, with a switch for English. The top bar is shown in all four colour themes. The design and the build order stand on the same page.
- Status: shutdown button, flow and warnings approved 2027-01-01. Update flow and screens NOT approved, waiting for what the owner wants changed. Nothing is built.

## Decided (owner, 2026-12-31)
- "Don't catch windows shutdown just add a shutdown shop button."
- "Yes we should use SemVer" (clients get only numbered releases that the owner approves).
- "For now only admin (me), later we can allow the client's own account as well once it's stable and safe enough."
- App installer public on GitHub and unsigned: "Yes that's fine if you think that's the simplest/cheapest option."
- The first version, with the button as a plain link beside Sign out, was refused: "No the client might mistake it for sign out it should be clearer with a read rounded box." ("read" is taken as red.)
- Windows test PC (question 9): "No windows tests untill I say so".
- 2027-01-01, on the changed page: "The shutdown button and the shutdown flow and warnings but the update flow and the UI is not". Read as: the shutdown part is approved, the update part and its screens are not.

## Changed after that answer
- "Shut down the shop" is a red button in a rounded box with the power icon, beside the clock, on the other side of the top bar from Sign out. Red #c62828 with white text: contrast 5.6 in all four themes.
- The page says what stays unproven without the Windows test, what can be checked on the laptop, and that the buttons stay hidden at clients until the test.

## Open
1. What should change in the update flow and its screens? The owner has not said yet.
2. Question 7 (`./shop stop`) and question 8 (the GitHub changes, including the Windows check for the two tasks) have no answer. Questions 4, 5 and 6 belong to the update part.

## Next step
Build the shutdown part: pull request 1, the clean stop in `./shop`, beside today's `./shop stop`. No code for the update part before its approval.
