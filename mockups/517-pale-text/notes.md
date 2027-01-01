# Darker texts and buttons, and the "Print after Sale" box inside its frame

- Issues: HassanMSh/osposleb#517 and HassanMSh/osposleb#630
- Page: https://claude.ai/artifact/MVifvZD5TetvXwn9CW38dC
- Branch: fix/pale-text
- Made: 2027-01-01, from the real sale till of `mislmani-dev` `9c4302cd0` in a test shop with made-up items. Arabic first, with switches for before and after, English and the four colour themes.
- Status: waiting

## Decided
- 2026-12-31, owner: "Yes". Answer to: make the pale texts and buttons darker, with a mockup first (#517).

## Open
1. Is this darker version right? Example: the $1.33 under 120,000 LL goes from a contrast of 1.9 to 5.3. Recommended: yes, because the shades are only just dark enough to read well (at least 4.5), so the till keeps its look.

## Next step
After the yes: move the colours of `css/new.css` into the app's shared colour rules. Receipts, invoices and kitchen tickets must not change, and the bright links on the dark top bar stay as they are. No app code before the yes.
