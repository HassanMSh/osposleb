# Item offers

Offers are available on the shop till. They can be added to normal, non-serialized items in the item form. Each offer has a whole number of at least two pieces, a price in LL, and its own barcode. Leave the barcode blank to have the system make one.

Offer barcodes cannot contain spaces and must not already belong to an item, item ID, kit, or another live offer. Numeric barcodes need at least eight digits. The item form explains which barcode already uses a rejected number.

Scan an offer barcode to add the whole offer. Scan it again to add another offer to the same line. Scan the regular item barcode to sell single pieces. The offer price stays the same when the single item price changes. Offers do not receive the automatic discount from Settings. A cashier with the discount permission can apply a percent discount to an offer. The whole-sale percent discount also applies.

Offer lines cannot be changed to a different price or quantity. Scan the barcode again or delete the line. An offer can cost more than buying its pieces separately; the till charges the offer price as entered.

Offer lines cannot be returned. Returning a receipt leaves those lines out and tells the cashier; other items on the receipt are returned with their share of the whole-sale discount. A receipt containing only offers cannot be returned. Scanning an offer barcode in Return mode is refused.

Removing an offer stops future scans. Its barcode remains reserved for a message and can be reused for another offer. Deleting the item also stops its offers from scanning; restoring the item makes its saved offers work again. Old receipts and reports keep the sold offer price even after an offer changes or is removed. The Discounts report lists cashier discounts, not the saving built into an offer.

Use **Print label** beside a saved offer to choose the number of copies (a whole number from 1 to 500) and print its barcode, item name, pieces, and LL price.
With the 40 × 25 mm settings in [Windows client install](windows-client-install.md), names of one or two lines fit one sticker; a longer name can run onto a second sticker.
Test that the label scans on the shop's actual scanner before relying on it.

Rolling back the offers migration removes the offers and their saved sale fields. Old offer sales would then display and report at their normal item price. Restore a database backup from before the rollback to keep offer history; do not roll back on a live shop without that backup.
