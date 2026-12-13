# Returns

Use Return items and scan or enter the sale receipt number to return items from a sale. The till loads only quantities that have not already been returned. You can return part of a line now and the rest later. Each return quantity must stay negative and cannot exceed what remains. The original price and discount stay fixed.

The till refuses a receipt that is not a completed sale, such as a held, cancelled, quote, work order, or another return. It also refuses a receipt when every original item has already been returned. Sales completed before receipt returns were tracked cannot be matched to their original lines; a staff member with **Return without a receipt** can add the items without the receipt.

An employee needs **Return items** to process returns. To return an item without scanning its receipt, the employee also needs **Return without a receipt**. That permission is needed when scanning an item or kit in return mode, adding a negative quantity, or adding an unlinked item to a receipt return. A return without a receipt uses today's item price and discount.

Do not delete a sale after its linked return is completed. The till refuses to delete that sale because deleting both could restore the stock twice. Delete the return first, then delete the sale if needed.
