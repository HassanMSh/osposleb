# Receiving deliveries in the shop

Use this guide to record merchant deliveries in the shop through Receivings.
It gives the owner two answers every month: how much was paid for stock, and how much profit was made.
LL means Lebanese pounds. Screen names are given in English, with the Arabic label in brackets.

## Why use Receivings

- Adding stock with the Items inventory button records only a quantity. It saves no price paid, so no report can say how much was spent on stock.
- With Items only, the wholesale price must be edited by hand every time the merchant changes the price. If someone forgets, the profit report is wrong.
- Receivings saves every delivery with its lines, prices, and LL total, and shows it in Reports.
- When `Deliveries update the wholesale price (average)` is ticked and stock stays above 0, Receivings rounds the average to the nearest 1,000 LL.
- A first delivery or a delivery made while stock is at or below 0 sets the wholesale price to the price paid for that line.
- If a delivery or merchant return leaves total stock at 0 or below, the wholesale price stays unchanged.
- If the setting is off or the paid unit cost rounds to the current wholesale price, the wholesale price does not change.
- The `Wholesale prices include VAT (items and deliveries)` setting decides whether the piece or box price typed in Receivings and its discounts already include VAT.
- When that setting is on, the receiving total is the typed price after discounts, and the report separates that total into its before-VAT subtotal and saved VAT; the average wholesale price still includes VAT.
- When that setting is off, Receivings adds VAT to the typed price after discounts, as before.
- Sale `Tax Included` does not affect receiving prices or VAT.
- This setting does not change prices charged on the till or saved sale history.
- Old sales never change. Each sale keeps the wholesale and retail price it was sold at.

## The one rule

- Every delivery goes through Receivings. Never add delivered stock with the Items inventory button.
- The Items inventory button is only for corrections: shelf counts, breakage, expired goods, and gifts.
- If staff mix the two, the spending report misses money and the average wholesale price goes wrong.

## One-time setup

1. Open Settings > General and tick `Deliveries update the wholesale price (average)` (`تحدّث التوريدات سعر التكلفة بالمتوسط`). Clear it when deliveries should leave the wholesale price alone; staff can then update the price by hand in Items. Save.
2. Tick `Wholesale prices include VAT (items and deliveries)` (`أسعار التكلفة تشمل الضريبة (الأصناف واستلام البضاعة)`) when merchant piece and box prices already include VAT; leave it clear when merchant prices exclude VAT.
3. Check that the LL exchange rate in Settings is correct. Receivings refuses to finish without a valid rate.
4. The administrator already has Receivings. For any other employee who receives deliveries, open Employees, edit the employee, tick Receivings and the stock location, and save. An employee opens and edits only the saved deliveries of the stock locations ticked here. A delivery or stock move with lines at several locations needs all of them; a deleted location does not count.
5. A new cashier does not get Receivings unless an administrator ticks it.
6. Open Merchant (`التاجر`) and add the goods and cost merchants the shop needs. The administrator has this page by default. To let another employee maintain it, open Employees, edit the employee, tick Merchant, and save. Receiving staff can use the picker without Merchant access.

## Add a new product

1. Open Items and create the product as usual: name, category, barcode, retail price (`السعر`), and VAT.
2. Leave `Non-stock` unticked so the quantity is tracked.
3. Set the stock quantity to 0. Do not type the delivered quantity here.
4. The wholesale price (`سعر التكلفة`) can stay at 0. The first receiving sets it.
5. Then record the delivery in Receivings as below.

## Record a delivery

1. From Home, open Receivings (`استلام الأصناف`).
2. The scan box is at the top. Scan or type a product in `Find or Scan Item` (`بحث/مسح باركود صنف`), then press Enter. You can also choose a search result or double-click the box. Use `New Item` to add a product; after it saves, it is added to this receiving.
3. With Items permission, when an unknown barcode is scanned in Receive mode, choose `Update an existing item` (`تحديث صنف موجود`) and scan an old piece, box, or offer barcode, or type the item name, or choose `Add a new item` (`إضافة صنف جديد`) and save the new product.
4. In the new item form, use `The scanned barcode is on a box` (`الباركود الممسوح هو لعلبة أو صندوق`) when the scanned code belongs to a box, then choose its name, pieces, cost, and optional selling price.
5. The Merchant, Currency, and Reference fields are in the next panel. The merchant picker searches active goods and cost merchants; it has no add button. Choose `No merchant` when the delivery is not assigned to one. Reference (`رقم المرجع`) appears only in Receive mode.
6. Every new receiving starts in USD. One currency covers the whole receiving: typing prices and paying the merchant. Prices and fixed discounts are entered in that currency. A currency change converts the amount tendered and shows the other currency in small text; change due is shown in the selected currency, and the saved item price stays in dollars.
7. Open `More` to change Receiving Mode, add comments, choose Print after sale, or choose a stock source or destination when more than one location is available.
8. New lines start as `Piece` (`قطعة`). Scan a saved small box (`علبة`) or big box (`صندوق`) barcode to add that unit, or choose one of the saved boxes by hand; choosing a box fills in its piece count and saved cost.
9. Quantity and Free count whole units on a box line. For 3 boxes with 1 box free, enter 3 in Quantity and 1 in Free; stock increases by 3 times the saved pieces per box, while the merchant charges for 2 boxes.
10. Enter costs with or without thousands separators. A box cost can be updated by typing its new cost and finishing the delivery; free units and discounts do not change the saved box cost. If the box has no saved cost, Receivings uses the piece cost multiplied by its pieces.
11. The box barcode appears under the stock text, and the cost shows the other currency with the equivalent piece cost on one line beneath it. The unit list contains Piece and the boxes saved for that item; a box already on a line remains available if it was removed from the item meanwhile.
12. The Total column shows both currencies and, when set, the VAT rate and amount. Receipts, reports, and returns by receiving number show the saved box name and price so the return reverses the original total. Scanning a box barcode in Return mode adds that box unit. Requisition mode continues to count pieces.
13. With `Wholesale prices include VAT (items and deliveries)` clear, VAT is added after discounts; with it on, typed piece or box prices and discounts already include VAT. Receivings splits an inclusive total into its before-VAT subtotal and VAT, rounds VAT to cents, and uses zero VAT for a zero rate. Sale `Tax Included` does not affect this rule. Receivings uses the item's VAT rates, or the default first rate when the item has none; destination-based tax adds no VAT. Example with LBP chosen and the setting on: a piece priced at 999,000 LL has a 900,000 LL subtotal and 99,000 LL VAT.
14. Changes save by themselves. Check every line against the merchant's invoice. If a change is refused, the line says `Not saved` with the reason and a `Try again` button. If the server does not answer or shows an error, the page sends the same change once more by itself; the server counts it only once. If that fails too, the line or scan says `The last change was not saved. Press Try again to continue.` Use `Try again` to resume saving; new scans and changes wait in order. A refused scan, such as a mistyped barcode, is listed under the scan box with `Try again` and `Remove` (`إزالة`). Press `Remove` to drop it; the other lines and failed scans stay, and Finish works again when nothing is left unsaved. An unknown barcode in Receive mode also has `Open` (`فتح`) in the failed scan list; only one recovery window opens at a time. A scan with no answer from the server has no `Remove`, because it may have been saved: use `Try again`. If it turns out the scan was refused, the reason and `Remove` appear. If a line you change was already deleted in another tab, the page says so once, drops the change, and Finish keeps working: check the list before you finish. Totals do not include changes that are not saved. If saving a new item in the item window gets no answer within 30 seconds, the window says the item may already be saved and its `Submit` stays blocked: close the window and scan the item again. If the window is closed while the item is still saving, `Try again` does not send that refused barcode again until the save ends, because a saved item is then added by itself; if the save fails or gets no answer within 30 seconds, `Try again` works again. When nothing is listed as not saved, a mode change waits for an item that is still saving; if that save fails or gets no answer, the mode stays as it was and a message says so.
15. To change an item's details, open More for its line and use the edit button. After saving, the existing line refreshes; it is not added a second time. A typed box price stays; an automatic box price follows the item's new wholesale price. The button shows only for employees who have Items. If deliveries update the wholesale price, finishing the receiving can recalculate a wholesale price that was just edited.
16. Choose Cash when paying from the drawer, or External (`خارجي`) when the money does not come from the drawer. Cash is the default for new receivings and older receivings with no payment type. Press `Finish` (`إنهاء`). Finish waits for saves to end. If a save failed, it stays on the page and points to the problem. If a code is left in the scan box, Finish stops and nothing is saved: press Enter to add it or clear the box, then press Finish again.
17. Stock goes up by all received units, including the free units, and the wholesale price follows the cost price rule above.
18. A negative price, a quantity below zero in Receive mode, zero quantity, or free quantity above the quantity is refused. To send goods back, change to Return mode and enter the quantity without a minus sign.

## Correct a merchant

Open Reports > Detailed Reports > Receivings, find the receiving, and press its edit button. Set or clear the merchant in the dropdown, then save. An active merchant can replace the current one. A deleted merchant stays on the receiving until it is changed.

## Receiving audit history

The app records who finished, edited, or deleted each receiving, with the receiving details and item lines saved at that point. An edit records the old and new employee, merchant, date, comment, and reference. These audit lines cannot be edited or deleted in the app. There is no screen to view them yet.

## When the merchant changes the price

1. Record the delivery in Receivings with the new price. Do not edit the wholesale price by hand.
2. If the shop wants a new selling price, open Items and change only the retail price.
3. Earlier sales keep their old prices.

## Correct older deliveries with VAT added twice

1. Run `./shop update`, then open Settings and turn on `Wholesale prices include VAT (items and deliveries)`.
2. Do this while the shop is closed. Finish or cancel any merchant return that is open in Receivings, then sign out on every register. Nobody signs in until step 5 is done. Leave the shop app running.
3. Run `./shop correct-delivery-vat` to see the deliveries and totals that would change; this check does not change data.
4. Run `./shop correct-delivery-vat --apply`; it takes a full backup automatically before it corrects any delivery.
5. Run `./shop correct-delivery-vat` once more; it must say that no deliveries need correction. If it lists a delivery, repeat step 4.
6. Open one corrected delivery and compare its VAT and the corrected merchant total with the invoice.
7. To go back, run `./shop restore ARCHIVE=<backup name>` using the backup name printed by the command; this restores the full backup, so sales and deliveries saved after it are lost.

If the command refuses, its message says whether a delivery was changed and what to do next:

- A return of a saved delivery is open: finish or cancel it. If the browser was closed and you cannot find the return, wait 2 hours.
- A saved amount does not match: stop, and send the message to support. One such delivery stops the correction of all of them.
- A line is listed because its item is exempt from VAT now: the command leaves that line as it was saved, with the VAT added. Compare the delivery with the invoice.

`./shop update` never runs this correction. Use the hand-run command only after checking the deliveries and the saved setting.

## Return goods to the merchant

1. Open Receivings and set `Receiving Mode` to `Return` (`إرجاع للتاجر`).
2. Scan the products or scan a saved delivery number to return its full contents. For a typed line, enter the quantity sent back, the price that was paid, and any free units without a minus sign. Typing 2 or -2 sends 2 back; after saving the page shows -2. A price of 0 stays 0. A return without a delivery number uses today's exchange rate.
3. Returning a saved receiving keeps its merchant, saved VAT rate, price-includes-VAT rule, and exchange rate, even if the setting or the item's tax settings changed later, and also after you change the mode and change it back to Return. A delivery saved without an exchange rate uses today's rate.
4. Keep deliveries and returns in separate receivings. If products are already on the page when you change between Receive and Return, all of them turn around: 4 received becomes 4 sent back, with its free units, discount, and VAT. Check the lines after changing the mode. Items from a saved delivery and other items cannot be in the same return: finish the first return, then return the other items separately, at today's rate. A list that holds both cannot be changed to Return: remove the other items first.
5. Only a plain delivery can be returned by number. A return, a mixed receiving, or a stock move is refused. To undo a return, record a delivery or delete the return in Reports > Detailed Reports > Receivings. To undo a stock move, move the stock back.
6. Choose Cash if the merchant's money goes into the drawer, or External (`خارجي`) if it does not. Press `Finish`. Stock goes down and the return is recorded in the report.

## Month-end reports

1. Money paid for stock: Reports > Detailed Reports > Receivings (`تقرير مفصل لاستلام البضاعة`). Pick the month and a merchant, or All merchants. Each delivery shows its merchant, currency, total including VAT, VAT, and saved LL total. Open a delivery to see free units and VAT by line. The footer's dollar total combines USD and LBP receivings after conversion to dollars; the LL total adds saved LL totals, and returns subtract from both. External payments still count toward purchases but not drawer cash. If an older receiving has no saved LL total, the report leaves the overall LL total blank instead of estimating it.
2. To see the monthly net total for one merchant, choose that merchant in the filter. The report includes its deliveries and returns. Old receivings remain unassigned and appear under All merchants only.
3. Profit: Reports > Summary Reports > Items (`تقرير ملخص الأصناف`). Pick the month and read the `Wholesale` and `Profit` columns.
4. In that report, the `Wholesale Price` and `Retail Price` columns show today's item prices, not the prices of each sale. Use the totals on the right.
5. Stock left on the shelf: Reports > Inventory Reports > Inventory Summary (`تقرير ملخص المخزن`). It shows quantity times today's wholesale price.
6. Read the value of the stock left from Inventory Summary. Money paid minus cost of goods sold gives another number when `Wholesale prices include VAT (items and deliveries)` is on, because profit reports take the VAT out of the cost of taxed items.

## Worked example

Starting with stock 0, at 90,000 LL per dollar, enter quantity 12, free 2, price $11.10, and VAT 11%, with `Wholesale prices include VAT (items and deliveries)` on. The ten paid units total $111.00, split into a $100.00 subtotal and $11.00 VAT; the wholesale price becomes $9.25 across all 12 received units. With the setting off, enter the VAT-exclusive price $10.00 for the same $111.00 total; the wholesale price becomes $8.33.

Tested on 2026-09-29 at 90,000 LL per dollar with a Pepsi 330ml item that started with stock 0.

| Step | Action | Stock | Wholesale price |
|---|---|---|---|
| 1 | Receive 10 at 90,000 LL ($1.00), total 900,000 LL | 10 | $1.00 |
| 2 | Sell 5 at $2.00 | 5 | $1.00 |
| 3 | Receive 10 at 135,000 LL ($1.50), total 1,350,000 LL, then change the retail price to $2.50 in Items | 15 | $1.33 |
| 4 | Sell 10 at $2.50 | 5 | $1.33 |

- Receivings report: 900,000 + 1,350,000 = 2,250,000 LL ($25) paid for Pepsi.
- Items summary: 15 sold, subtotal $35.00, wholesale $18.30, profit $16.70.
- Inventory summary: 5 left at $1.33, which is $6.65.
- The average is rounded to the nearest 1,000 LL before it is saved in dollars to 2 decimals, so $18.30 + $6.65 is $24.95 instead of $25.

## Limits

- LL prices are rounded to the nearest 1,000 LL and kept in dollars with two decimals. This works while the exchange rate is below 100,000 LL per dollar. Dollar prices are kept as typed, with two decimals.
- The average price does not track which batch each unit came from. When old stock sells after a price change, profit is close but not exact. In the example the exact profit is $17.50.
- Stock added through Items before the shop starts using Receivings has no purchase record. The spending report starts from the first receiving.
- If the shelf count is wrong or below zero, the average price goes wrong. Correct counts with the Items inventory button when they are found.
- Old receivings remain without a merchant. Choose one for new deliveries when you want to report monthly totals by merchant.
- Going back to an older app version after deliveries were saved with `Wholesale prices include VAT (items and deliveries)` on shows their VAT twice; restore a backup or keep the new version.
