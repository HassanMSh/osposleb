# Shop till discounts

Staff with the discount permission can enter discounts as a percent. The shop till supports a percent on each item and a percent on the whole sale; the restaurant till supports percent discounts on item lines. Cashiers no longer enter LL discount amounts. Percent whole-sale discounts are shared in proportion to each line's discounted price.

When a cashier types an item quantity or line percent, the till rounds it to three or two decimal places as soon as it enters the cart, matching the saved sale line.

A typed item discount is saved when the cashier leaves the percent box. If Complete, F12, Add Payment or Suspend is pressed first, the till saves the change and shows a message: check the new total, then press again. The whole-sale discount is given only with Apply. Until it is applied or cleared, the till does not complete or suspend the sale.

VAT is recalculated after a whole-sale percent discount. The receipt shows the total before the discount, the discount once, and the total to pay; its VAT amount reflects the discounted sale.

An administrator can set **Maximum discount (%)** in Settings > General. Leave it empty or set it to 100 for no limit. Otherwise, a cashier with **Give Discount** can apply up to that percent to each line and, on the shop till, separately to the whole sale. The stock `admin` account and employees with **Unlimited Discount** can exceed the limit; they still need **Give Discount** to change a discount.

The limit does not apply to item offers, customer or configured default discounts, or item-kit discounts. A held sale or quote with an existing discount above the limit can still be completed. The cashier can leave that discount as it is or lower it, but cannot raise it further while it is above the limit. This also applies when an older held discount is converted to a percent on resume.

Older held sales, quotes and held returns without a receipt that have a fixed line discount are converted to the matching percent when resumed: the saved per-unit discount divided by the unit price, rounded to two decimal places and capped at 100%. A fixed whole-sale discount is converted against the cart's rounded LL line total, rounded to two decimal places and capped at 100%. Rounding can move the total slightly. This conversion happens only when resuming a sale to continue it; printed documents, completed sales and lines returned against a receipt keep their saved amounts.

Customer, item-kit and global default discounts are now percent-only. Existing fixed values are ignored by the till. If a customer or kit form is opened with an old fixed value, its discount box is blank. Type a percent before saving, or the form saves no discount. The item-kit price preview treats an old fixed value as no discount. No saved completed sales or linked receipt returns are changed: their fixed amounts, totals, receipts, invoices and reports remain as saved.

When a receipt is returned, each line keeps its saved item discount and its share of the whole-sale discount. Each partial refund is capped at what is still left on that line, and the last part gives back the exact remainder. All parts together never refund more dollars than the sale amount. When the source sale has a saved LL rate, the same limit applies to the LL total; otherwise the till uses today's rate. Offer lines cannot be returned.

The Discounts report lists per-item discounts only. Its totals cover the full quantity, and returns lower the total; its count is sale lines, not return lines. Sales, profit, payment, and VAT reports are calculated after the whole-sale discount.

Rolling this update back removes saved whole-sale discounts from completed sales. Restore the database backup made before the update to keep those discounts.
