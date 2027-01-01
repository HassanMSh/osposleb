# Cashier QA scenarios

This file lists the cashier journeys to check before a release: creating items, making sales, and using the restaurant till.

Every scenario has an ID. The browser suite in `tests/qa-e2e/` runs the same IDs automatically, so a manual tester and the script report against the same list.

The expected money values assume dollar storage with two decimals, item-form prices entered in LBP, VAT 11% added on top of the price, and an exchange rate of 89,500 LL per dollar.

## Run the automated suite

Use a throwaway copy of the shop, never the live shop database. The suite creates items, employees, and sales, and it changes settings.

```bash
cd tests/qa-e2e
npm install
npm run qa -- --base http://127.0.0.1:18098 --mysql-container <mysql container name>
```

- `--base` is the address of the throwaway shop.
- `--mysql-container` is optional. With it, the suite checks saved values in the database and records the database queries made during each scenario. The database must have its slow query log turned on with a zero time limit for the query counts to appear.
- `--only ITEM-01,SALE-*` runs a subset.
- Results go to `tests/qa-e2e/out/<time>/`: `summary.md` for people, `results.json` for tools, plus screenshots and query logs.
- Run the suite with the app in production mode. Development mode loads about 140 separate script and style files per page and a debug toolbar, so its timings mean nothing.

## Setup

The suite does these steps first. A manual tester does them once.

| ID | Who | What to do |
|---|---|---|
| SETUP-1 | Admin | Set the shop language to Arabic (Lebanon), time zone to Asia/Beirut, currency `$`, two decimals. |
| SETUP-2 | Admin | Set the default tax name to `VAT` and rate to `11`. Leave "tax included" off. Set the pound rate to 89,500. |
| SETUP-3 | Admin | Turn on "generate a barcode if empty". |
| SETUP-4 | Admin | Create a cashier employee with Arabic as their language and the normal cashier permissions only. |
| SETUP-5 | Cashier | Create the test items: a $10.00 taxable item with a known barcode, a $10.00 tax-exempt item with an Arabic name, a $0.00 item, an out-of-stock item, a serialized item, and an item whose barcode starts with zeros. |

## Creating items

The cashier opens Items, clicks New Item, fills the form, and saves. Start each row from a valid item: name, category, cost, price, and stock filled.

| ID | What the cashier does | Expected result |
|---|---|---|
| ITEM-01 | Creates a normal item: name, category, cost 626500 LL, retail price 895000 LL, stock 5. | The item saves as $7.00 cost and $10.00 retail in storage, and the Items list shows 626,500 LL cost and 895,000 LL retail. |
| ITEM-02 | Leaves the name empty. | The form shows an error and does not save. |
| ITEM-03 | Leaves the category empty. | The form shows an error and does not save. |
| ITEM-04 | Leaves cost, price, stock, receiving quantity, or reorder level empty, one at a time. | Each empty field blocks the save. |
| ITEM-05 | Enters cost 0. | Saves with cost 0.00. |
| ITEM-06 | Enters price 0. | Saves with price 0.00. |
| ITEM-07 | Enters cost -1 LL. | The form and server reject the negative cost without saving. |
| ITEM-08 | Enters retail price -1 LL. | The form and server reject the negative price without saving. |
| ITEM-09 | Enters a price of 100000000000001. | The form refuses it. |
| ITEM-10 | Enters 940000.50, then 940000,50. | The dot form stores $10.50 and reopens at 940000 LL; record what the comma form does. |
| ITEM-11 | Uses an Arabic name, such as `حليب طازج`. | Saves and can be found by searching in Arabic. |
| ITEM-12 | Uses a mixed name, such as `حليب UHT 1L`. | Saves and displays in the right order. |
| ITEM-13 | Uses a 255-character Arabic name, then a 256-character name. | The 255-character name saves in full; the 256-character name shows an error and does not save. |
| ITEM-14 | Puts HTML and a script tag in the name and description. | The text shows as plain text and nothing runs. |
| ITEM-15 | Leaves the barcode empty. | A barcode starting with `20` is generated. |
| ITEM-16 | Uses a barcode that another item already has. | The form reports the duplicate and does not save it. |
| ITEM-17 | Uses barcode `0012345`. | The leading zeros are kept. |
| ITEM-18 | Uses a barcode with spaces, such as ` 12 34 `. | Record what is stored. Today the spaces are kept. |
| ITEM-19 | Uses a barcode with punctuation, such as `AB-12/34`. | Record what is stored and whether a scan finds it. |
| ITEM-20 | Admin creates a goods merchant, then opens an item and picks it. | The active goods merchant is offered and saved on the item. A deleted merchant is not offered for a new item. |
| ITEM-21 | Sets stock for two locations. | Each location keeps its own number. The shop has one location today. |
| ITEM-22 | Sets stock to 0, then -1, then 1.5. | Record what is accepted and how it displays. |
| ITEM-23 | Sets receiving quantity to 0, then 3. | 0 becomes 1. 3 is kept. |
| ITEM-24 | Sets reorder level to 0, then 5. | Both are kept. |
| ITEM-25 | Writes a description in Arabic and English. | The text is kept. |
| ITEM-26 | Adds a PNG picture and a JPEG picture, then removes one. | Both thumbnails show, and Remove works. |
| ITEM-27 | Ticks "allow alternative description". | In a sale, the line description can be edited. |
| ITEM-28 | Ticks "serialized". | In a sale, the line asks for a serial number and the quantity cannot be changed. |
| ITEM-29 | Keeps the default VAT. | A $10.00 sale totals $11.10. |
| ITEM-30 | Sets its own VAT of 5%. | A $10.00 sale totals $10.50. |
| ITEM-31 | Sets two taxes of its own. | Both show in the sale. |
| ITEM-32 | Marks the item tax-exempt, then zero-rated. | No VAT is charged, and the receipt shows the right marker. |
| ITEM-33 | Enters its own VAT as blank, -1, 101, and text. | Each one is refused. |
| ITEM-34 | Admin turns on destination tax, then HSN codes. | The extra field appears and is saved. |
| ITEM-35 | Chooses each stock type and item type. | The choice is saved. The kit type is disabled. |
| ITEM-36 | Admin turns on multi-pack. The cashier opens New Item. | The form opens and the pack fields save. |
| ITEM-37 | Admin creates a custom attribute. The cashier fills it. | The value is saved. |
| ITEM-38 | Ticks "deleted". | The item leaves the normal list and shows under the deleted filter. |
| ITEM-39 | Edits one item, then bulk-edits the category of two items. | Only the chosen items change. |
| ITEM-40 | Imports items from the CSV template. Looks for a copy item button. | The import works. There is no copy button. |
| ITEM-41 | Imports a new item with an active goods merchant ID in `Supplier ID`, then updates an item with an active cost merchant ID. | Both items save the selected merchant ID. |
| ITEM-42 | Updates an item with an empty or whitespace-only `Supplier ID` cell, then imports a new item with an empty cell. | The update keeps its current merchant; the new item has no merchant. |
| ITEM-43 | Imports a file containing a valid row and a row with an unknown, deleted, text, zero, negative, or decimal `Supplier ID`. | The error names the failing line and invalid ID; no row from the file is saved. |

## Making sales

The cashier opens the register. "Scan" means typing the barcode and pressing Enter, which is what a barcode scanner does. Use the $10.00 taxable item unless the row says otherwise.

| ID | What the cashier does | Expected result |
|---|---|---|
| SALE-01 | Logs in and opens the register. | The register is in Arabic, right to left, with the cursor in the item box. |
| SALE-02 | Scans a known barcode. | One line. Total $11.10. |
| SALE-03 | Scans two barcodes very quickly. | Both are added once, in order. |
| SALE-04 | Scans the same item twice. | Quantity 2. Total $22.20. |
| SALE-05 | Searches an Arabic name and picks the result. | The right item is added. |
| SALE-06 | Searches an English name and picks the result. | The right item is added. |
| SALE-07 | Scans an unknown barcode. | An error shows and the cart does not change. |
| SALE-08 | Presses Enter with an empty item box. | Nothing happens. |
| SALE-09 | Scans the barcode with leading zeros. | The right item is added. |
| SALE-10 | Scans the same item 5 times while the server is slow. | Quantity 5. No scan is lost. |
| SALE-11 | Scans more than 20 times while the server is slow. | Scans beyond the limit are dropped with a clear warning, and the register reloads. |
| SALE-12 | Changes a line quantity to 3. | Total $33.30. |
| SALE-13 | Changes a line quantity to 0.5. | Record what happens. If allowed, the total is $5.55. |
| SALE-14 | Changes a line quantity to 0, then -1. | Record what happens. |
| SALE-15 | A normal cashier looks at the taxable line price without a line discount. | The base price shows 895000 LL with muted $10.00; no customer-paid unit hint appears, and the price cannot be edited. |
| SALE-16 | A cashier with the price-change permission sets the price to 1790000 LL without a line discount. | The stored base price is $20.00 and the total is $22.20; no customer-paid unit hint appears. |
| SALE-17 | A cashier with Give Discount enters 10% on a line. | The line and sale total update; the input has no LL option. |
| SALE-18 | Looks for a fixed LL discount on a line. | The input has no LL option. A fixed request is refused without changing the cart. |
| SALE-19 | A cashier with Give Discount enters 10% on the whole sale in the shop till. | The sale discount is applied; the input has no LL option. Cash already typed in the change helper stays, and the change follows the new total. |
| SALE-20 | Admin sets a default 10% discount. The cashier scans the item. | Total $9.99. |
| SALE-21 | Admin sets a default 1% discount. The cashier scans the item. | Total $10.99. |
| SALE-22 | Adds two items and removes the first. | Only the second remains. |
| SALE-23 | Scans the out-of-stock item. | A warning shows. Record whether the sale can finish. |
| SALE-24 | Sells the $0.00 item. | Total $0.00. The sale finishes without payment. |
| SALE-25 | Enters a serial number on the serialized item. | The serial is saved on the sale. |
| SALE-26 | Changes the alternative description on a line. | The new description is saved. |
| SALE-27 | Creates a new item from the register. | The item is added to the cart. |
| SALE-28 | Looks for a customer picker. | There is none. Sales are walk-in only. |
| SALE-29 | Finishes a sale with no customer. | The sale saves. |
| SALE-30 | Enters $21.10 in the change helper and presses Complete. | The sale saves in one action with an exact $21.10 payment; the receipt shows $21.10 and 1,888,000 LL with no change. |
| SALE-31 | Enters $20.00 in the change helper and presses Complete. | The helper shows $8.91 and 797000 LL change; the sale saves the exact $11.10 due and the receipt shows no change. |
| SALE-32 | Enters $5.00 in the change helper and presses Enter there. | The helper shows 5 less the total; no payment is recorded, the full $11.10 remains due, and Complete stays available. |
| SALE-33 | Enters $5.00 in the change helper and presses Complete. | The sale saves the exact $11.10 due in one action, and the receipt shows no change. |
| SALE-34 | Switches to Quote mode, presses Add Payment, then deletes that payment. | The payment is the exact amount due and nothing stays due; after the delete the full amount due returns. |
| SALE-35 | Looks for card or cheque payment. | Cash only in this shop. |
| SALE-36 | Looks for a pay-later option. | There is none. |
| SALE-37 | Looks for gift card or rewards. | There is none. |
| SALE-38 | Scans the $10.00 exempt item, confirms its unit and sale total show 895000 LL, then enters 1000000 in the pound change helper. | Shows $1.17 and 105000 LL change. No payment is recorded. |
| SALE-39 | Scans the same item, then enters 20 in the dollar change helper. | Shows $10.00 and 895000 LL change. |
| SALE-40 | Looks for a way to record a payment in pounds. | There is none. Payments are recorded in dollars. |
| SALE-41 | Suspends the sale. | The register empties and the sale is held. |
| SALE-42 | Opens held sales and resumes it. | The cart comes back. |
| SALE-43 | Cancels a sale. | One confirmation, then the cart empties. |
| SALE-44 | Finishes a sale and reprints the receipt. | Both receipts show the sale number, items, total, and cashier. |
| SALE-45 | Turns "print after sale" off and on. | The setting controls whether printing starts. |
| SALE-46 | Looks for invoice mode. | Only sale, quote, and return are offered. |
| SALE-47 | Makes a quote. | A quote is saved without payment. |
| SALE-48 | In return mode, scans an item and presses Complete with the hidden prefilled negative amount. | The return saves with a negative line and a negative cash payment. |
| SALE-49 | In return mode, enters `POS <number>` of an earlier sale. | The earlier lines come back as negative lines. |
| SALE-50 | A cashier tries to delete a finished sale, then the admin does. | The cashier is refused. The admin succeeds and the stock goes back. |
| SALE-51 | Clicks the trash button on a cart line. | A question names the item and asks whether to remove it; the line stays in the cart. A click while a scan is still being saved does nothing. |
| SALE-52 | Opens the remove question, then clicks Cancel or presses Esc. | The question closes, the line stays in the cart, and focus returns to the item box. |
| SALE-53 | Opens the remove question, then scans another barcode by typing it and pressing Enter or Tab. | The question stays open; nothing is removed or added, and no text lands in the item box. |
| SALE-54 | Opens the remove question and presses Del, then repeats with Esc and the numpad decimal key. | Del removes the line once; Esc cancels and leaves the line; the numpad decimal key does not remove it. After Del, cash already typed in the change helper stays when other lines remain. |

Money checks to repeat on SALE-30, SALE-44, and SALE-49:

- One taxable $10.00 item and one exempt $10.00 item total $21.10 and 1,888,000 LL from the rounded line sum.
- With "tax included" on, a $10.00 item totals $10.00, of which about $0.99 is VAT.
- Three taxable $0.05 items total $0.17, with $0.02 VAT and 15,000 LL from the rounded line sum.

## Restaurant till

These scenarios are manual. The browser suite in `tests/qa-e2e/` does not run them yet.

Setup once as admin: set Till layout to Restaurant and Add-on category to `Add-ons` in Settings > General, then create these standard, non-stock, No VAT items: Burger $10.00 and Cola $2.00 in category `Food`, and No onion $0.00 and Extra cheese $1.00 in category `Add-ons`.

Run each scenario once as the Arabic cashier and once as the English admin.

| ID | What the cashier does | Expected result |
|---|---|---|
| REST-01 | Opens the register, taps two items, opens the change helper with the calculator button and types 50 in dollars. | There is no item or barcode box; items are picked by tapping. The change helper opens in a pop-up and gives the change in dollars and in pounds, and the pay buttons stay on screen. |
| REST-02 | Taps Burger, Cola, Burger. | Three lines in that order; the second Burger is not merged into the first. |
| REST-03 | Taps Burger, No onion, Extra cheese, Burger, Cola. | The two add-ons show under the first Burger with a `+`; the total is $23.00 and 2,059,000 LL. |
| REST-04 | Taps Burger twice in a row. | One line with quantity 2. |
| REST-05 | Gives one line a 10% discount, then another line 5% with the + button. | There is no % or LL switch. Each line total drops by its discount and the sale total matches the sum of the lines. |
| REST-06 | Completes REST-03 with cash. | The receipt prints, then the kitchen ticket on a new page: sale number, date and time, lines in order with add-ons indented, and no prices. The Comments box is hidden on the restaurant till (#201), so the ticket has no comment. |
| REST-07 | Reprints the sale from the receipt page, then from the sales list. | Both the receipt and the kitchen ticket print again, in that order. |
| REST-08 | Checks the receipt. | No zero VAT line shows. |
| REST-09 | Returns the sale in Return mode, and separately suspends a sale. | Neither prints a kitchen ticket. |
| REST-10 | Admin sets Till layout back to Shop. | The item box and barcode scanning are back, repeated scans merge into one line, and no kitchen ticket prints. |
| REST-11 | On the T80A, completes REST-03. | The printer cuts between the receipt and the kitchen ticket. Hardware check, still to run on the real printer (#154). |
| REST-12 | Taps Burger, Cola, then taps the Burger line in the cart, then Extra cheese. | The Burger line is highlighted as the chosen line; Extra cheese goes under Burger, not after Cola; the total is $13.00. |
| REST-13 | Continues REST-12: changes the Burger quantity to 2, then gives Burger a discount. | Extra cheese keeps its own quantity and price; only the Burger line changes. |
| REST-14 | Continues REST-13: deletes the Burger line. | Extra cheese is deleted with it; Cola stays and becomes the chosen line. |
| REST-15 | Admin lists restaurant section names in Settings > General, saves, and opens the restaurant till. | Listed sections appear in that order, unlisted sections follow in A to Z order, and the add-on section stays last unless it is listed higher up, in which case it takes its listed place. When the add-on section is on the last line, a new section appears just before it. |
| REST-16 | With a third section and item set up, opens an empty till, taps section 3, and adds an item; repeats for separate complete, cancel, and suspend cases, then starts a sale and resumes the suspended one. | After each item reload, section 3 stays open with its tab marked `aria-selected="true"` and `active`, and other panels hidden; empty and resumed sales open on the first section. |
| REST-17 | Opens the till and taps Burger and Cola. | The bill area shows only Total to pay ($12.00) and its pound amount. The item count, Subtotal, VAT, Payments Total, Amount Due, Amount Due in pounds, and the Comments box are hidden. On the shop till all of these still show. |
| REST-18 | Opens the restaurant till in English and Arabic, uses section tabs, item buttons, bill controls, and payment buttons, then clears Click sound on the restaurant till and saves. | Each normal section and its items share a colour; colours repeat after eight sections, add-on items stay white and dashed, and the selected tab keeps a clear outline. Buttons make a short click while the setting is on and stay silent after it is cleared. The shop till has no section colours or click sound. |
| REST-19 | At 1366x768 and 1920x1080, tap two items, open the helper, compare 50 dollars and a pound amount with the shop till, close it by Escape, its close button and an outside click, then repeat after adding an item and completing with F12 and Enter while open and closed. | The restaurant has no helper under Total to pay; its calculator button stays beside Complete without wrapping, opens above the page with the amount field focused and updated change for the current total, and every close leaves the sale unchanged. After an item reload the helper uses the new total, and F12 and Enter still complete the sale. |
| REST-20 | Admin sets Kitchen stock category to `Kitchen stock`; cashier opens the restaurant till, searches, types, and scans an ingredient, then repeats with Shop layout and with the setting empty. | Restaurant menu and search hide the ingredient, typed and scanned adds fail, and the Shop layout and empty-setting restaurant layout still show it. |

## Receivings and kitchen stock

| Scenario | Actor | Action | Expected |
| --- | --- | --- | --- |
| RECV-01 | Admin | Adds 5 kg of `Chicken (kg)` at 85,000 LL per kg and completes the purchase at rate 89,500. | Stock rises by 5; the receiving stores a $4.75 total, a 425,000 LL total, and the 89,500 rate; the receipt and Reports > Receivings show both totals. |
| RECV-02 | Admin and cashier | Unticks Receivings or a location for the cashier, then ticks both and checks the cashier menu and access; creates a new cashier. | Unticked access is refused; ticked access shows the Receivings button and allows a purchase; a new cashier has no Receivings grant. |
| RECV-03 | Admin | Enters a negative LL unit price and tries to edit and complete the receiving. | The edit and completion are refused, and no receiving, stock, or average-cost change is saved. |
| RECV-04 | Admin | In Receive mode, enters a negative quantity, zero, and a quantity below 0.0005; then enters 2 and -2 in Return mode. | Receive edits below zero and zero quantities are refused without changing the line. In Return mode, both 2 and -2 save as -2; valid returns remain allowed. |
| RECV-05 | Admin | With average cost on and the rate at 90,000, complete case 1, case 10, and case 12 through Receivings in both till layouts, then sell one item in each layout. | Case 1 saves $1.02 after rounding its exact 91,500 LL average up to 92,000 LL, case 10 uses its $1.20 paid price, case 12 completes and keeps its $1.67 cost, and both tills still charge the item's retail price. |
| RECV-06 | Admin | Receive 12 units with 2 free and 11% item VAT, in USD and LBP: at $10 with `Wholesale prices include VAT (items and deliveries)` off, then at $11.10 with it on. | The merchant is paid $111, stock rises by 12, and wholesale cost is $8.33 with the setting off or $9.25 with it on. With the setting off, LBP entry at 100,000 with 2 free is exactly 1,000,000 before VAT; 12 units at 50,000 with 11% VAT total 666,000. |
| RECV-07 | Admin | Use an exempt item, an item with two tax rows, an item with one own rate, and an item with only the default rate. Repeat with Tax Included on and destination-based tax on. | Exempt and destination-based receiving lines add no VAT; other lines use the own rates summed or the default first rate. Tax Included does not remove receiving VAT. |
| RECV-08 | Admin | Switch USD to LBP and back after typing changed price, fixed discount, quantity, free units, amount tendered, comments, and reference; complete in both till layouts and all four themes, in Arabic and English. | Each typed value is kept at its converted value without drift, the saved dollar unit price has two decimals, and screen, receipt, report, and drawer cash use the same total. |
| RECV-09 | Admin | Return a saved delivery with free units and VAT after changing the item's tax rate, then type 2 and -2 for a line with a fixed discount. | The full return is the exact negative of the saved net, VAT, total, and LL total; typed returns accept positive free units, and both typed signs save and display as -2 with the negative fixed discount. |
| RECV-10 | Employee with Items access, then without it | Edit an item from an existing receiving line, close a second dialog without saving, and use New Item; repeat with no Items grant. | Saving refreshes every matching line without adding a duplicate, updates an untyped cost but keeps a manually changed cost and chosen pack size, and New Item still adds. The edit button and refresh action are unavailable without the Items grant. |
| RECV-11 | Cashier with Receivings but no Merchant grant | Open Receive and Return, use the merchant picker, scan an item while changing the merchant, change currency and mode, then finish. Check Arabic and English in all four themes. | Active goods and cost merchants are searchable and available without the Merchant page grant. The choice survives scans and mode or currency changes, and Finish saves the shown choice. Requisition hides the picker and saves no merchant. |
| RECV-12 | Admin | Record USD and LBP receivings and a return for one merchant, then open the detailed report for the month with that merchant, All merchants, `0`, and `all`. | The merchant filter includes its deleted history, rows and footer follow the filter, USD and LBP values both contribute to the dollar and LL totals, returns subtract, and `0` and `all` mean no merchant filter. An older receiving with no saved LL total leaves the LL footer blank. |
| RECV-13 | Admin | Open an existing receiving with a deleted merchant, change it to an active merchant, clear it, then post an invalid merchant ID. | The edit window shows the current deleted merchant and active choices; changing and clearing save; an invalid ID returns an error without changing the receiving or its inventory date. A deleted merchant remains on its receipt and report row. |
| RECV-14 | Admin and cashier | Finish a USD receiving, finish an LBP receiving, create a return and requisition, edit a receiving, and delete it in both till layouts. | Each saved change has an audit line with the logged-in employee and the saved receiving fields and lines. Edit lines include the old and new values; deleting the receiving keeps its audit line. There is no audit screen yet. |
| RECV-15 | Admin | Open a receiving edit window, leave every field unchanged, then save. Choose a different receiving employee, change the merchant, clear the merchant, and save each change. | An unchanged save creates no audit line. Each changed save records the logged-in employee as the actor and includes employee, merchant, date, comment, and reference on both sides. |
| RECV-16 | Admin | In both till layouts, add a delivery line, change to Return and back to Receive; change a return to Requisition; then finish a cart with a negative Receive line and a positive Return line. | Mode changes turn existing quantities, free units, and fixed discounts to the right direction while percent discounts and VAT keep their signs. Receive refuses a negative line; Finish turns positive Return lines negative and saves nothing until checked and finished again. |
| RECV-17 | Admin | In both till layouts, scan an item twice and a kit in Return mode, and try a saved return, a mixed receiving, a stock move and a plain delivery by number. Clear the list. Save a delivery of 10 pieces at 90,000 LL with the exchange rate at 90,000, change the rate to 100,000, and load the delivery in Return mode. Scan another item and press Remove beside the refused scan. Change to Receive and back to Return, then finish. Return the other item separately. | Scanned items and kit lines are negative. All four numbers are refused with the open list unchanged. The loaded delivery comes at its saved prices, including a zero price, and refuses the other item. Its total is the pounds that were paid, before and after the mode change and on the receipt, not the higher amount at 100,000. The separate return uses 100,000. Stock moves between two locations still move the same quantity as before. |
| RECV-18 | Admin | In both till layouts, scan a good item, two mistyped barcodes, and another good item, then press Finish. Remove one refused scan, then the other. Repeat with the connection cut during a scan. | Each refused scan is listed with Remove, and removing one keeps the other. The cursor returns to the scan box, and Finish works after the last one is removed with the right lines, total, and stock. A scan with no answer has no Remove and blocks Finish until Try again saves it once. |
| RECV-19 | Admin | In both till layouts, drop the server's answer to a mistyped scan and to a good scan, then press Try again. Open the receiving in a second tab, delete a line there, then change and delete that line in the first tab. | The mistyped scan is refused again with its reason, and the good scan counts once. The missing line shows its reason once and Finish works. A change with no answer still blocks Finish. |
| RECV-20 | Admin using Arabic in both till layouts | Save a receiving as External, view it in English and Arabic, then return part of it as External and part as Cash. | The saved value is `External`, the screen shows External in English and خارجي in Arabic, External is last after Cash in the payment choices, and the external return lowers purchases without changing drawer cash while the cash return raises drawer cash. |

## Expenses

| ID | Who | What to do | Expected result |
| --- | --- | --- | --- |
| EXP-01 | Admin | Add an expense category, then record an expense paid by Cash. | The expense appears in Expenses and Reports > Summary Reports > Expenses by categories with the same amount. |
| EXP-02 | Cashier without Expenses permission | Open the menu and visit `/expenses`. | Expenses is not in the menu and the page shows the normal no permission result. |
| EXP-03 | Admin using Arabic | Open Expenses and Expense categories. | Both pages show Arabic text and read from right to left. |
| EXP-04 | Admin using Arabic | On a new expense, open the date picker, pick a day, an hour and a minute. | The picker opens under the field at calendar size, shows Arabic month and day names, and fills in the chosen date and time. Same check in English. |
| EXP-05 | Admin using Arabic in both till layouts | Save an External expense, switch to English and back, then filter the expense list by External. | The saved value is `External`, the screen shows External in English and خارجي in Arabic, Cash remains the default, and the filtered list and summary contain only external expenses. |

## Reports (manual)

These checks cover Reports in both till layouts and in English and Arabic.

| ID | Who | What to do | Expected |
| --- | --- | --- | --- |
| REPORT-01 | Admin | In both till layouts, make cash and card sales, complete a return, add a cash receiving and a cash expense, then open Reports in English and Arabic. | Sales today, this week, and this month match Summary Sales; drawer cash equals cash sales minus cash receivings minus cash expenses; the weekly range starts Monday. |
| REPORT-02 | Admin | Switch the graph through Hour, Day, Week, Month, and Year, then print today's sales from Reports. | Every range shows the right buckets, empty buckets are zero, only Total sales shows its saved LBP amount or unavailable note, payment and drawer lines show dollars only, and printing returns to Reports. |
| REPORT-03 | Employees with limited grants | Open Reports as an employee without reports_sales, then as an employee with reports_sales but without reports_receivings. | The first employee sees no overview row and the direct graph, totals, and receipt URLs return no data; the second employee sees sales but no drawer tile or receiving and expense receipt lines. |
| REPORT-04 | Admin | Compare today, this week, and this month with earlier sales in both date-only and date-time modes, including an earlier sale after the current clock time and a 31st against February. | Each tile shows one Better, Worse, or Same line with an absolute currency amount when needed; comparisons use the same time, weeks start Monday, shorter months clamp to their last day, and zero or negative earlier totals use the same difference rule. |
| REPORT-05 | Admin | Add completed sales and returns on tied days, weeks, and months, then open Reports in both till layouts and both languages. | Best day, week, and month subtract returns, use Monday weeks, include the current incomplete period, choose the earliest tie, show store and saved LBP amounts, and localize dates. |
| REPORT-06 | Admin | Open Reports at 1440, 1100, 800, 500, and 390 pixels in English LTR and Arabic RTL, with and without reports_receivings access. | The new rows (top row and best sales) do not overflow. The older panels' overflow is tracked in #222. |
| REPORT-07 | Admin | In both till layouts, record $500 in cash sales, a $200 External receiving, and a $50 External expense. Then change the expense to Cash and back. | Drawer cash is $500, purchases are $200, expenses are $50, and net is $250. With the expense set to Cash, only drawer cash changes, to $450; the per-account table also ignores external amounts and keeps that account's cash amounts. |
| REPORT-08 | Admin | In both till layouts, sell items from active and deleted merchants and from two items with no merchant, then return one no-merchant item. Open the Merchants Summary Report and its graph, then the detailed report for No merchant in Arabic and English and all four themes. | Each merchant keeps its own row, all no-merchant items share one final row, and its table, graph, details, and summary include the return with matching totals. The detailed picker starts with No merchant and includes deleted and cost merchants. |

## Speed and repetitive work

| ID | What is measured | Result on 2026-09-23 |
|---|---|---|
| PERF-01 | Search and scan speed with 5,000 items. | About 30 to 40 ms per request on the server. |
| PERF-02 | A 10-item sale: scan 10 barcodes, type the cash in the change helper and press Complete. | About 1.5 seconds and 2 clicks with the old Add Payment step. Not re-measured with one-step Complete. |
| PERF-03 | A 10-item sale where 3 lines need a quantity change. | Blocked by the line edit error. |
| PERF-04 | Creating 5 items one after another. | About 6.6 seconds, 2 clicks per item. |
| PERF-05 | The held sales list with 1, 10, and 50 held sales. | Opens without delay. |

## Not covered

- Real barcode scanners, receipt printers, and cash drawers. The suite types barcodes. It does not use a device.
- Printed paper output. The suite checks the receipt page only.
- The Windows shop computer.
- The restaurant till scenarios. They are run by hand.
