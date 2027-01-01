# Darker texts and buttons, and the "Print after Sale" box inside its frame

- Issues: HassanMSh/osposleb#517 and HassanMSh/osposleb#630
- Page: https://claude.ai/artifact/MVifvZD5TetvXwn9CW38dC
- Branch: fix/pale-text
- Made: 2027-01-01, from the real sale till of `mislmani-dev` `9c4302cd0` in a test shop with made-up items. Arabic first, with switches for before and after, English and the four colour themes.
- Status: waiting. 2027-01-01, owner: "The images are not rendering in the mockup". The first version showed the till in embedded pages. The exact cause on the owner's device was not found, because the published page could not be opened signed in from the work session. The page now has all pictures inside `index.html` and loads nothing else.
- Files: `index.html` is the page for the owner. `till-*.html`, `buttons-*.html`, `css/new.css` and `mock.js` are the captured pages the pictures were taken from, for example `till-ar.html#default-old` and `till-ar.html#default-new`.

## Decided
- 2026-12-31, owner: "Yes". Answer to: make the pale texts and buttons darker, with a mockup first (#517).

## Open
- 2027-01-01, owner, about the darker version: "Why the darker tone?" This is a question, not an approval.
1. Which one: (a) small texts and buttons darker, as in the mockup, or (b) only the small texts darker, and the buttons and messages stay as they are? Example: in both, the $1.33 under 120,000 LL goes from 1.9 to 5.3. In (b) the white text on the green Complete button stays at 2.4 and on the grey Suspend button at 2.6; in (a) they become 4.8 and 4.9. Recommended: (a), because the button texts are nearly as pale as the small amounts.

## Next step
After the choice: move the colours of `css/new.css` into the app's shared colour rules. Receipts, invoices and kitchen tickets must not change, and the bright links on the dark top bar stay as they are. No app code before the choice.
