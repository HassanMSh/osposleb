# Returns

The till remembers which sale a return came from, so the same receipt cannot be refunded twice.

On the shop till, sold lines with positive quantities and returned lines with negative quantities cannot be mixed in a new cart.
Finish or empty the cart before changing between Sale or Quote and Return.
In Return mode, the till refuses a receipt scan while sold lines remain, instead of replacing the current cart.
A new shop return cannot mix lines linked to a receipt with lines returned without a receipt.
The till refuses either mix before changing the cart or its payments.
A receipt scan replaces existing linked return lines, as before.
Previously saved mixed carts keep their stored lines when reopened, reprinted, reported, or completed.

## Return with the receipt (shop till)

1. Set Register Mode to **Return**.
2. Scan the receipt, or type its number, for example **POS 120**.
3. The till loads only the lines and quantities that have not been returned yet.
4. Delete the lines the customer keeps, or lower the quantity.
5. Quantities stay negative, so **-1** returns one piece.
6. Complete the return as usual.

The price and item discount are the ones from the sale and cannot be changed.
A linked return uses the item's cost saved on the sale for profit reports.
The receipt return uses the source sale's saved Lebanese pound rate when one exists.
Partial returns and shop boxes use that same source rate.
A source sale without a saved rate uses today's rate.
The source receipt's whole-sale discount is refunded at its saved rate.
Each partial refund is capped at the amount still available on that receipt line.
The last part of a line refunds exactly what is left, so all parts together never exceed what was paid in dollars.
When the source sale has a saved rate, the same limit applies to the Lebanese pound total.
Offer lines cannot be returned.
The customer can bring the rest back later with the same receipt.
If another register's return changes your amount, the till shows the new amount, clears entered payments, and asks you to check the new total before completing again.
If a held return is worth less when you open it again, the till clears the payment typed before.
The till also refuses a refund that is higher than the return is worth, and clears it.
The same rules apply to VAT: the last part gives back the VAT that is left on the receipt.

## When the till refuses a receipt

| Message | Why | What to do |
|---|---|---|
| Nothing is left to return | Everything returnable on it was already returned | Nothing more can be refunded |
| Not a completed sale | It is a held or cancelled sale, a quote, a work order, or another return | Use the receipt of the sale itself |
| From before receipt returns were tracked | The sale was completed before this update | Someone with **Return No Receipt** can return the items without the receipt, after checking the price on the paper receipt |
| The quantity is no longer available | Another register returned it first, so nothing was saved | Scan the receipt again to see what is left |
| The return amount changed | Another register returned part of the same receipt first | Check the refreshed total and complete the return again |

A held return does not count as refunded until it is completed.
Previously held returns that mix receipt-linked and loose lines can still be opened and completed.

## Return without a receipt

Scanning an item in Return mode, or typing a negative quantity, is a return without a receipt.
It needs both **Return Items** and **Return No Receipt** permissions.
It uses today's price and exchange rate, not the price the customer paid.
The till cannot check whether the item was already refunded.

The restaurant till has no box to scan a receipt, so every return there is a return without a receipt.
Restaurant returns keep using today's exchange rate.

## Deleting a sale that was refunded

The till refuses to delete a sale while a completed return belongs to it, because the stock would be added back twice.
Delete the return first, then the sale.

## Going back to an older version

Rolling back the update removes the link between returns and sales, so receipts could be refunded twice again.
After installing the update again, all earlier receipts count as "before the update".
Restore the backup made before the update if you need to go back.
