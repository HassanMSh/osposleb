# Darker texts and buttons, and the "Print after Sale" box inside its frame

- Issues: HassanMSh/osposleb#517 and HassanMSh/osposleb#630
- Page: https://claude.ai/artifact/MVifvZD5TetvXwn9CW38dC
- Branch: fix/qa-accepted-colours (first made on fix/pale-text, which is not merged)
- Made: 2027-01-01, from the real sale till of `mislmani-dev` `9c4302cd0` in a test shop with made-up items. Arabic first, with switches for before and after, English and the four colour themes.
- Status: refused. 2027-01-01, owner: "Change nothing".
- Before the answer: 2027-01-01, owner: "The images are not rendering in the mockup". The first version showed the till in embedded pages. The exact cause on the owner's device was not found, because the published page could not be opened signed in from the work session. The page now has all pictures inside `index.html` and loads nothing else.
- Files: `index.html` is the page for the owner. `till-*.html`, `buttons-*.html`, `css/new.css` and `mock.js` are the captured pages the pictures were taken from, for example `till-ar.html#default-old` and `till-ar.html#default-new`.

## Decided
- 2026-12-31, owner: "Yes". Answer to: make the pale texts and buttons darker, with a mockup first (#517).
- 2027-01-01, owner: "Why the darker tone?" Answered: pale text is hard to read, 1.9 to 2.6 against the usual 4.5.
- 2027-01-01, owner: "Change nothing". Answer to: darken texts and buttons, darken only the small texts, or change nothing. So the colours stay, and #630 is not built unless the owner asks for it.

## Open
Nothing.

## Next step
None for the app. The screen checks in `tests/qa-shop` accept exactly the pale texts known on this date. Do not propose darker colours again without a new reason.
