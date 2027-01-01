# Update the shop from Office, by approved releases

- Issue: HassanMSh/osposleb#508, part 3 (with #318)
- Page: https://claude.ai/artifact/PZqbtFodhZ9SWWu6jZeyA2
- Branch: `feat/shop-shutdown-updates`
- Made: 2027-01-01, from the real Configuration page of a test shop with made-up names, times and versions. Arabic first, with a switch for English, and all four colour themes.
- Status: mockup and release flow approved by the owner on 2027-01-01. Two of the five questions are partly open. Nothing is built.

## Decided (owner)
- 2026-12-31: "Yes we should use SemVer" (clients get only numbered releases that the owner approves).
- 2026-12-31: "For now only admin (me), later we can allow the client's own account as well once it's stable and safe enough."
- 2026-12-31: App installer public on GitHub and unsigned: "Yes that's fine if you think that's the simplest/cheapest option."
- 2026-12-31: "No windows tests untill I say so".
- 2027-01-01: the first version, a link in the top bar beside Sign out, was refused: "the update flow and the UI is not" (approved).
- 2027-01-01: "Agreed move it to the office". Answer to: move "Update the shop" out of the top bar to its own page under Office > Configuration, and keep the steps after the click.
- 2027-01-01: "Mockup approved", after the changed page with the Updates tab was shown.
- 2027-01-01, in the planner tab: "Yes" to this flow and to 2.0.0 as the first number. The owner approves the version on GitHub, GitHub prepares a draft release, the owner presses Publish. The shop does not check by itself. `admin` opens Updates in Office, presses "Check for updates", sees the version and the changes, presses Update and types the password. The shop updates, and the app at its next start. This answers questions 1, 3 and 4, and the release job in question 5.

## Open
- Question 2: releases come from `mislmani` for now. Recommended: yes.
- Rest of question 5: the owner switches on "immutable releases" in the repository settings, the shop image gets the release number as a second tag, and the app gets the library electron-updater. Recommended: yes.

## Next step
The shutdown button comes first, then releases, then the Updates page.
