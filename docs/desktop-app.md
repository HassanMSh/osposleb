# Desktop app

The OSPOS Till app opens the shop in one desktop window. The shop and restaurant layouts use the same printer setup. It is made for Windows. There is also a Linux version, see [Use it on Linux](#use-it-on-linux).

## Install and set up

1. Install Docker Desktop and start the shop as described in [Windows client install](windows-client-install.md).
2. Get the installer from GitHub: open the repository's **Actions** page, choose **Desktop app**, open the newest successful run, and download `ospos-till-windows-installer`. You must be signed in to GitHub. Unzip it and run the installer. The app is installed for the current Windows user and adds a desktop shortcut.
3. Start OSPOS Till. On the first start, Printer settings opens by itself. If the shop is still starting, the app waits and checks again every three seconds.
4. Enter the shop address. Use `http://localhost/`, or the port configured for this shop, such as `http://localhost:8080/`. On a register that connects to a shop server, use the server's `https://` address after [trusting its certificate](multi-register-setup.md#3-checklist-for-every-other-pc).
5. Choose the receipt printer and barcode label printer from the list. Leave a printer on **Not used** if the shop does not have it. The app saves each Windows printer name for this Windows user.
6. In the shop, open Settings > Barcode and use the label settings in [Windows client install](windows-client-install.md), with **Number in row** set to 1. With a higher number, two barcodes share one label. Then set paper size and print quality in each Windows printer driver's Printing Preferences and Printing Defaults. Set the receipt paper to 80 mm and the label paper to the exact label size, for example 40.6 × 26.7 mm.
7. If the cash drawer is connected to the receipt printer, enable the driver's open drawer or kick drawer option.
8. Select Save. Sign in to the shop. The app keeps its own login between restarts.

Use Printer settings in the app menu to change the address or printers. If a saved printer is removed or renamed in Windows, the app reports the missing printer and never sends that job to another printer. Reconnect the printer and choose **Try again**, or pick another one in Printer settings.

Zoom with Ctrl `+`, Ctrl `-` and Ctrl `0` (reset), with Ctrl and the mouse wheel, or from the OSPOS Till menu: 10% a step, from 50% to 200%. The number pad works too. The app keeps the zoom after it is closed.

Right-click a text box for Cut, Copy and Paste, or selected text for Copy. After a right-click on the page, the scanner still types into the scan box.

## Close and reopen the shop

- The red **Shut down the shop** button appears only in OSPOS Till on the shop PC, with a local `http://localhost/` address and both shop tasks registered.
- Sign in to the shop Windows account and run `./shop shop-tasks` before staff sign in to register the tasks. Restart OSPOS Till afterwards.
- Staff see a warning when another employee is still signed in, and can cancel without changing the sale they were entering.
- Confirming saves the shutdown request and opens a local status page while the shop closes cleanly.
- The status page reports whether the shop closed and whether Windows will turn this PC off in 60 seconds.
- **Unfinished and held sales stay saved.**
- After a successful close, **Open the shop** starts it again without another OSPOS sign-in.
- PCs that connect to the shop over HTTPS do not show the button.
- The button stays hidden on Linux, in a browser, and until both Windows tasks exist.

## Use it on Linux

The Linux version is one AppImage file for 64-bit Intel and AMD computers. It runs without installing.

1. On the repository's **Actions** page, choose **Desktop app**, open the newest successful run, and download `ospos-till-linux-appimage`. You must be signed in to GitHub. Unzip it.
2. Allow the file to run and start it, with the version you downloaded:

   ```bash
   chmod +x OSPOS-Till-1.1.0.AppImage
   ./OSPOS-Till-1.1.0.AppImage
   ```

3. Set the shop address and printers as in [Install and set up](#install-and-set-up), steps 3 to 5 and 8.

- Printing goes through CUPS, the Linux print system. Add the printers there first, and set the paper size in each printer's CUPS options. The app lists the CUPS queue names.
- Receipt printers, label printers, paper cutting and cash drawers are **expected** to work on Linux, not verified: none was tested on a real device.
- An `https://` shop address with the shop's own certificate was not tested on Linux.
- The app needs FUSE (`fusermount3`), which most desktop systems have. Without it, start the file with `--appimage-extract-and-run`.
- The app keeps Chromium's sandbox on, which needs unprivileged user namespaces. On a system that blocks them, such as Ubuntu 24.04 with its default settings, the app shows a message and closes.
- Settings and login are kept in `~/.config/ospos-till-desktop`. To update, close the app and replace the file. To remove the app, delete the file.

## What prints where

- Daily Sales on the till shows the signed-in cashier's own completed sales and today's totals, with a copy button for each receipt and a day summary. Show sales under Reports lists all users by default, can be narrowed to one cashier and a date period, and opens a receipt when a row is clicked. **Print a copy** records a reprint; the top Print button prints checked receipts or the period summary on the receipt printer.
- Barcode labels print silently to the selected label printer, one page per label. The label window closes after a successful print and stays open after a failure.
- Invoices and other pages open the normal Windows print dialog. Ctrl+P also opens that dialog.
- Reload, zoom, full screen and quit are in the OSPOS Till menu.

The app does not set paper size, quality, or printer defaults. Windows driver settings control them.

The installed desktop app 1.1.0 does not need an update for these print changes.

## Update or remove

Close OSPOS Till, then run the new installer. It updates the app and keeps its saved settings and login. To remove the app, use Windows Settings > Apps. Uninstalling the app does not delete its settings.

Windows may warn that the installer is from an unknown publisher because it is unsigned. Choose **More info**, then **Run anyway**, only for an installer you downloaded from this repository's Actions page.

## Test at the shop

Before using the app for sales, check these items on the shop computer:

- Complete a sale. The receipt prints once on the receipt printer.
- On Daily Sales, print the signed-in cashier's day summary and one receipt copy; check that a till-only cashier can open Daily Sales but cannot open Show sales under Reports.
- On Show sales, choose one cashier and a date range, check the title and totals, open a receipt from its row, and use **Print a copy**. Check all four colour themes in Arabic and English.
- On Expenses, apply a date range, filter and search, then print. Check that the full matching list and payment totals appear on an 80 mm slip.
- Set the shop language to Arabic and print a receipt. Check Arabic letters and direction.
- Print a barcode label. Check that one label uses the full label size and scan its barcode.
- Turn the receipt printer off and complete a sale. Write down what Windows and the app show. Windows may accept the job and keep it in its queue, so the app can only say that a job was sent, not that paper came out.
- Check that the cash drawer opens after the receipt, if it is connected.
- Scan a barcode to add an item. Also test a message box and cancel-sale confirmation, then check that the scanner still types into the till.
- Zoom with Ctrl `+`, Ctrl `-` and Ctrl `0`, also from the number pad, and with Ctrl and the mouse wheel.
- Right-click the scan box and paste. Select text on the page, right-click it and copy. After each, scan a barcode and check that it adds the item.
- In the restaurant layout, check that the customer receipt and kitchen ticket print in the right order.
- Restart the PC, open OSPOS Till, and check that the login page shows and both printers are still selected. Sign in and check that a sale left open before the restart is still there.
- Close OSPOS Till with a sale open and open it again. The login page shows; after signing in the sale is still there.
- Set Settings > General > "Sign out after (minutes) without use" to 1. Leave the till alone for a minute: it goes to the login page with "You were signed out after 1 minutes without use." Scan an item about 50 seconds after the last touch and check that the till stays signed in. Set the minutes back to 10.
- Stop the shop, start OSPOS Till and confirm the waiting page appears. Start the shop and confirm the app opens it by itself.
- Test both the shop and restaurant layouts. A real-device check is required for each printer and drawer.

No receipt printer, label printer or cash drawer has been verified with this desktop app on a real device yet.
