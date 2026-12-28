# Returns

The till remembers which sale a return came from, so the same receipt cannot be refunded twice.

On the shop till, sold lines (positive quantities) and returned lines (negative quantities) cannot be mixed in a new cart. Finish or empty the cart before changing between Sale or Quote and Return. In Return mode, do not scan a receipt while sold lines remain: the till refuses instead of replacing the current cart. This applies to pieces, kits, offers, and boxes. Previously saved mixed carts keep their stored lines when reopened, reprinted, reported, or completed.

## Return with the receipt (shop till)

1. Set Register Mode to **Return**.
2. Scan the receipt, or type its number, for example `POS 120`.
3. The till loads only what has not been returned yet. Delete the lines the customer keeps, or lower the quantity. Quantities stay negative: `-1` returns one piece.
4. Complete the return as usual.

The price and discount are the ones from the sale and cannot be changed. The customer can bring the rest back later with the same receipt.

## When the till refuses a receipt

| Message | Why | What to do |
|---|---|---|
| Nothing is left to return | Everything on it was already returned | Nothing more can be refunded |
| Not a completed sale | It is a held or cancelled sale, a quote, a work order, or another return | Use the receipt of the sale itself |
| From before receipt returns were tracked | The sale was completed before this update | Someone with **Return No Receipt** can return the items without the receipt. Check the price on the paper receipt |
| The quantity is no longer available | Another register returned it first. Nothing was saved | Scan the receipt again to see what is left |

A held return does not count as refunded until it is completed.

## Return without a receipt

Scanning an item in Return mode, or typing a negative quantity, is a return without a receipt. It needs two permissions: **Return Items** and **Return No Receipt**. It uses today's price, not the price the customer paid, and the till cannot check whether the item was already refunded.

The restaurant till has no box to scan a receipt, so every return there is a return without a receipt.

## Deleting a sale that was refunded

The till refuses to delete a sale while a completed return belongs to it, because the stock would be added back twice. Delete the return first, then the sale.

## Going back to an older version

Rolling back the update removes the link between returns and sales, so receipts could be refunded twice again. After installing the update again, all earlier receipts count as "before the update". Restore the backup made before the update if you need to go back.
