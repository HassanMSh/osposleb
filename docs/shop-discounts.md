# Shop till discounts

Staff with the discount permission can set a discount on one item or on the whole sale. An item discount is entered as a percent or as a Lebanese pound amount per unit. Percent whole-sale discounts are shared in proportion to each line's discounted price. LL whole-sale discounts are shared in proportion to each line's total including excluded TVA. Enter a percent, or enter a Lebanese pound amount in multiples of 1,000. The cashier can change or remove either discount before completing the sale.

An LL whole-sale discount is taken from the final total, including TVA, so the final LL total is exactly the total before discount minus the entered amount. TVA is recalculated after the discount. The receipt shows the total before the discount, the discount once, and the total to pay; its TVA amount reflects the discounted sale. Percent discounts keep their existing calculation. The restaurant till keeps its existing discount controls.

Rolling this update back removes saved whole-sale discounts from completed sales. Restore the database backup made before the update to keep those discounts.
