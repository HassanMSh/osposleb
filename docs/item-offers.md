# Item offers

Offers are available on the shop till. They can be added to normal, non-serialized items in the item form. Each offer has a whole number of at least two pieces, a price in LL, and its own barcode. Leave the barcode blank to have the system make one.

Saved boxes are stored in the same barcode table as offers, so one live barcode cannot be used by an item, kit, offer, or box. Box rows have a box name and cost; their optional selling price is not an offer price.

Each item can save one small box and one big box, each with its own barcode, whole piece count, cost in LL, and optional selling price in LL.

Offer forms, labels, the quick window, till scans, and audit offer lists only read offer rows. A box barcode is refused on the sales till and is used by Receivings instead.

The box section is shown only in the shop item form. Restaurant item forms do not show or edit saved boxes.

Offer barcodes cannot contain spaces and must not already belong to an item, item ID, kit, another live offer, or a saved box. Numeric barcodes need at least eight digits. The item form explains which barcode already uses a rejected number.

Scan an offer barcode to add the whole offer. Scan it again to add another offer to the same line. Scan the regular item barcode to sell single pieces. The offer price stays the same when the single item price changes. Offers do not receive the automatic discount from Settings. A cashier with the discount permission can apply a percent discount to an offer. The whole-sale percent discount also applies.

Offer lines cannot be changed to a different price or quantity. Scan the barcode again or delete the line. An offer can cost more than buying its pieces separately; the till charges the offer price as entered.

Offer lines cannot be returned. Returning a receipt leaves those lines out and tells the cashier; other items on the receipt are returned with their share of the whole-sale discount. A receipt containing only offers cannot be returned. Scanning an offer barcode in Return mode is refused.

Removing an offer stops future scans. Its barcode remains reserved for a message and can be reused for another offer. Deleting the item also stops its offers from scanning; restoring the item makes its saved offers work again. Old receipts and reports keep the sold offer price even after an offer changes or is removed. The Discounts report lists cashier discounts, not the saving built into an offer.

Use **Print label** beside a saved offer to print its barcode, item name, pieces, and LL price. Test that the label scans on the shop's actual scanner before relying on it.

Rolling back the offers migration removes the offers and their saved sale fields. Old offer sales would then display and report at their normal item price. Restore a database backup from before the rollback to keep offer history; do not roll back on a live shop without that backup.

Rolling back the saved-box migration marks box rows deleted before removing box fields, so a box never becomes an offer. It also changes NULL offer prices to zero before making offer prices required again. Restore a database backup from before the rollback to keep the saved boxes and prices.
