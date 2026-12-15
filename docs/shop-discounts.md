# Shop till discounts

Staff with the discount permission can set a discount on one item or on the whole sale. An item discount is entered as a percent or as a Lebanese pound amount per unit. Percent whole-sale discounts are shared in proportion to each line's discounted price. LL whole-sale discounts are shared in proportion to each line's total including excluded TVA. Enter a percent, or enter a Lebanese pound amount in multiples of 1,000. The cashier can change or remove either discount before completing the sale.

A typed item discount is saved when the cashier leaves the box, after both the amount and % or LL. If Complete, F12, Add Payment or Suspend is pressed first, the till saves the change and shows a message: check the new total, then press again. The whole-sale discount is given only with Apply. Until it is applied or cleared, the till does not complete or suspend the sale.

An LL whole-sale discount is taken from the final total, including TVA, so the final LL total is exactly the total before discount minus the entered amount. TVA is recalculated after the discount. The receipt shows the total before the discount, the discount once, and the total to pay; its TVA amount reflects the discounted sale. Percent discounts keep their existing calculation. The restaurant till keeps its existing discount controls.

An administrator can set **Maximum discount (%)** in Settings > General. Leave it empty or set it to 100 for no limit. Otherwise, a cashier with **Give Discount** can apply up to that percent to each line and, on the shop till, separately to the whole sale. The stock `admin` account and employees with **Unlimited Discount** can exceed the limit; they still need **Give Discount** to change a discount.

The limit does not apply to item offers, customer or configured default discounts, or item-kit discounts. A held sale or quote with an existing discount above the limit can still be completed. The cashier can leave that discount as it is or lower it, but cannot raise it further while it is above the limit.

When a receipt is returned, each item gives back its own part of the whole-sale discount. LL refunds are rounded to 1,000 LL, so returning a receipt one unit at a time can differ from the original by up to 500 LL for each return. Returning the whole receipt at the same exchange rate gives back exactly what was paid. If the exchange rate changed, the LL refund uses today's rate.

The Discounts report lists per-item discounts only. Its totals cover the full quantity, and returns lower the total; its count is sale lines, not return lines. Sales, profit, payment, and TVA reports are calculated after the whole-sale discount.

Rolling this update back removes saved whole-sale discounts from completed sales. Restore the database backup made before the update to keep those discounts.
